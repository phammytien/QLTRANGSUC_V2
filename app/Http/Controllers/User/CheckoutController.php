<?php

namespace App\Http\Controllers\User;

use App\Helpers\ImageHelper;
use App\Http\Controllers\Controller;
use App\Services\VNPayService;
use Illuminate\Http\Request;
use App\Models\Jewelry;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Cart;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class CheckoutController extends Controller
{
    protected $vnPayService;

    public function __construct(VNPayService $vnPayService)
    {
        $this->vnPayService = $vnPayService;
    }

    /**
     * Hiển thị trang checkout từ cart
     */
    public function index(Request $request)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $selectedItems = $request->query('selected_items');

        if ($selectedItems) {
            $selectedIds = explode(',', $selectedItems);
            $cartItems = Cart::getUserCart(Auth::id())
                ->whereIn('jewelry_id', $selectedIds);
            $total = $cartItems->sum('price');
        } else {
            $cartItems = Cart::getUserCart(Auth::id());
            $total = Cart::getCartTotal(Auth::id());
        }

        if ($cartItems->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Giỏ hàng của bạn đang trống');
        }

        return view('user.checkout.index', compact('cartItems', 'total'));
    }


    /**
     * Xử lý thanh toán từ giỏ hàng
     */
    public function store(Request $request)
    {
        if (!Auth::check()) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vui lòng đăng nhập để đặt hàng!',
                    'redirect' => route('login'),
                ], 401);
            }
            return redirect()->route('login')->with('error', 'Vui lòng đăng nhập để đặt hàng!');
        }

        $rules = [
            'fullname' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'required|string|max:500',
            'note' => 'nullable|string|max:1000',
            'payment_method' => 'required|in:cod,bank_transfer,vnpay'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dữ liệu không hợp lệ',
                    'errors' => $validator->errors()
                ], 422);
            }
            return back()->withErrors($validator)->withInput();
        }

        $user = Auth::user();

        // If the client sent a list of selected items, use those. Otherwise use full cart.
        $selectedItemsInput = $request->input('items');

        if ($selectedItemsInput && is_array($selectedItemsInput) && count($selectedItemsInput) > 0) {
            // Normalize selected items into map jewelry_id => quantity
            $selectedMap = [];
            $selectedIds = [];
            foreach ($selectedItemsInput as $it) {
                if (!isset($it['jewelry_id'])) continue;
                $jid = (int) $it['jewelry_id'];
                $qty = isset($it['quantity']) ? max(0, (int)$it['quantity']) : 1;
                if ($qty <= 0) continue;
                $selectedMap[$jid] = $qty;
                $selectedIds[] = $jid;
            }

            if (empty($selectedIds)) {
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'Không có sản phẩm hợp lệ được chọn.']);
                }
                return redirect()->route('cart.index')->with('error', 'Không có sản phẩm hợp lệ được chọn.');
            }

            // Load only the cart items that match selected ids
            $cartItems = Cart::getUserCart($user->id)->whereIn('jewelry_id', $selectedIds);

            if ($cartItems->isEmpty()) {
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'Các sản phẩm đã chọn không còn trong giỏ hàng.']);
                }
                return redirect()->route('cart.index')->with('error', 'Các sản phẩm đã chọn không còn trong giỏ hàng.');
            }

            // Recompute total server-side using cart price and requested quantity
            $totalAmount = 0;
            foreach ($cartItems as $ci) {
                $reqQty = $selectedMap[$ci->jewelry_id] ?? $ci->quantity;
                $totalAmount += ($ci->price * $reqQty);
            }
        } else {
            $cartItems = Cart::getUserCart($user->id);

            if ($cartItems->isEmpty()) {
                if ($request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Giỏ hàng của bạn đang trống'
                    ]);
                }
                return redirect()->route('cart.index')->with('error', 'Giỏ hàng của bạn đang trống');
            }

            $totalAmount = Cart::getCartTotal($user->id);
        }

        DB::beginTransaction();
        try {
            // Tạo đơn hàng với trạng thái tùy theo phương thức thanh toán
            $orderStatus = $request->payment_method === 'vnpay' ? 'chờ thanh toán' : 'chờ xử lý';
            
            $order = Order::create([
                'user_id' => $user->id,
                'total_amount' => $totalAmount,
                'status' => $orderStatus,
                'payment_method' => $request->payment_method,
                'payment_status' => $request->payment_method === 'vnpay' ? 'chờ thanh toán' : 'chưa thanh toán',
                'notes' => $this->formatCheckoutNotes($request),
            ]);

            // Tạo chi tiết đơn hàng
            // If selectedMap exists, use requested quantities; otherwise use cart item quantities.
            $selectedMap = isset($selectedMap) ? $selectedMap : null;
            $removedIds = [];

            foreach ($cartItems as $item) {
                $qty = $item->quantity;
                if ($selectedMap !== null) {
                    $qty = $selectedMap[$item->jewelry_id] ?? $item->quantity;
                }

                OrderDetail::create([
                    'order_id' => $order->id,
                    'jewelry_id' => $item->jewelry_id,
                    'quantity' => $qty,
                    'unit_price' => $item->price,
                ]);

                // Giảm số lượng tồn kho (nếu có field stock)
                $jewelry = Jewelry::find($item->jewelry_id);
                if ($jewelry && isset($jewelry->stock)) {
                    $jewelry->stock = max(0, $jewelry->stock - $qty);
                    $jewelry->save();
                }

                // Track removed ids to delete only selected items from cart
                $removedIds[] = $item->jewelry_id;
            }

            // Nếu thanh toán VNPay, chuyển hướng đến VNPay
            if ($request->payment_method === 'vnpay') {
                $orderInfo = "Thanh_toan_don_hang_" . $order->id;
                $vnpayUrl = $this->vnPayService->createPaymentUrl(
                    $order->id,
                    $totalAmount,
                    $orderInfo,
                    route('checkout.vnpay.callback')
                );

                // Lưu thông tin đơn hàng vào session để xử lý sau khi thanh toán
                Session::put('vnpay_order_' . $order->id, [
                    'cart_items' => $removedIds,
                    'selected_map' => $selectedMap
                ]);

                DB::commit();

                if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Chuyển hướng đến VNPay...',
                        'redirect' => $vnpayUrl,
                        'is_vnpay' => true
                    ]);
                }

                return redirect($vnpayUrl);
            }

            // Xử lý các phương thức thanh toán khác (COD, Bank Transfer)
            // Nếu có selectedMap, chỉ xóa các sản phẩm đã chọn; nếu không, xóa toàn bộ giỏ hàng
            if (isset($selectedMap) && is_array($removedIds) && count($removedIds) > 0) {
                foreach ($removedIds as $rid) {
                    Cart::removeItem($user->id, $rid);
                }
            } else {
                Cart::clearCart($user->id);
            }

            DB::commit();

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Đặt hàng thành công! Cảm ơn bạn đã mua sắm tại cửa hàng.',
                    'order_id' => $order->id,
                    'redirect' => route('home')
                ]);
            }

            return redirect()->route('home')->with('success', 'Đặt hàng thành công! Cảm ơn bạn đã mua sắm tại cửa hàng.');
        } catch (\Exception $e) {
            DB::rollback();

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Có lỗi xảy ra khi đặt hàng. Vui lòng thử lại.'
                ], 500);
            }

            return back()->with('error', 'Có lỗi xảy ra khi đặt hàng. Vui lòng thử lại.')->withInput();
        }
    }

    /**
     * Xử lý callback từ VNPay
     */
    public function vnpayCallback(Request $request)
    {
        $inputData = $request->all();
        
        if (!$this->vnPayService->validateResponse($inputData)) {
            return redirect()->route('home')->with('error', 'Dữ liệu không hợp lệ từ VNPay');
        }

        $vnp_ResponseCode = $inputData['vnp_ResponseCode'];
        $vnp_TxnRef = $inputData['vnp_TxnRef'];
        $vnp_Amount = $inputData['vnp_Amount'] / 100; // Convert back from VNPay format
        
        // Extract order ID from transaction reference
        $orderId = explode('_', $vnp_TxnRef)[0];
        $order = Order::find($orderId);

        if (!$order) {
            return redirect()->route('home')->with('error', 'Không tìm thấy đơn hàng');
        }

        DB::beginTransaction();
        try {
            if ($vnp_ResponseCode === '00') {
                // Thanh toán thành công - chuyển về trạng thái chờ xử lý để admin duyệt
                $order->update([
                    'status' => 'chờ xử lý',
                    'payment_status' => 'đã thanh toán',
                    'vnpay_txn_ref' => $vnp_TxnRef,
                    'vnpay_response_code' => $vnp_ResponseCode
                ]);

                // Xóa sản phẩm khỏi giỏ hàng
                $orderData = Session::get('vnpay_order_' . $orderId);
                if ($orderData && Auth::check()) {
                    $removedIds = $orderData['cart_items'];
                    $selectedMap = $orderData['selected_map'];

                    if (isset($selectedMap) && is_array($removedIds) && count($removedIds) > 0) {
                        foreach ($removedIds as $rid) {
                            Cart::removeItem(Auth::id(), $rid);
                        }
                    } else {
                        Cart::clearCart(Auth::id());
                    }
                }

                Session::forget('vnpay_order_' . $orderId);
                
                DB::commit();
                
                return redirect()->route('user.orders.index')
                    ->with('success', 'Thanh toán thành công! Đơn hàng #' . $order->id . ' đã được xác nhận và đang chờ xử lý.');
            } else {
                // Thanh toán thất bại
                $order->update([
                    'status' => 'đã hủy',
                    'payment_status' => 'thất bại',
                    'vnpay_txn_ref' => $vnp_TxnRef,
                    'vnpay_response_code' => $vnp_ResponseCode
                ]);

                // Hoàn lại số lượng tồn kho
                $orderDetails = OrderDetail::where('order_id', $order->id)->get();
                foreach ($orderDetails as $detail) {
                    $jewelry = Jewelry::find($detail->jewelry_id);
                    if ($jewelry && isset($jewelry->stock)) {
                        $jewelry->stock += $detail->quantity;
                        $jewelry->save();
                    }
                }

                Session::forget('vnpay_order_' . $orderId);
                
                DB::commit();

                $errorMessage = $this->vnPayService->getResponseDescription($vnp_ResponseCode);
                return redirect()->route('cart.index')
                    ->with('error', 'Thanh toán thất bại: ' . $errorMessage);
            }
        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->route('home')->with('error', 'Có lỗi xảy ra khi xử lý thanh toán');
        }
    }

    /**
     * Hiển thị trang checkout cho sản phẩm đơn lẻ (mua ngay)
     */
    public function show(Request $request)
    {
        $jewelry_id = $request->query('jewelry');
        $quantity = max(1, (int) $request->query('quantity', 1));

        if (!$jewelry_id || !is_numeric($jewelry_id)) {
            return redirect()->route('home');
        }

        $jewelry = Jewelry::with('category')->find($jewelry_id);
        if (!$jewelry) {
            return redirect()->route('home');
        }

        $image = ImageHelper::getMainImage($jewelry);
        $total_amount = $jewelry->price * $quantity;
        $user = Auth::user();

        return view('user.checkout', compact('jewelry', 'image', 'quantity', 'total_amount', 'user', 'jewelry_id'));
    }

    private function formatCheckoutNotes($request)
    {
        $notes = [];
        $notes[] = "Họ tên: " . $request->fullname;
        $notes[] = "SĐT: " . $request->phone;
        if ($request->email) {
            $notes[] = "Email: " . $request->email;
        }
        $notes[] = "Địa chỉ: " . $request->address;
        $notes[] = "Thanh toán: " . $this->getPaymentMethodText($request->payment_method);

        if ($request->note) {
            $notes[] = "Ghi chú: " . $request->note;
        }

        return implode("\n", $notes);
    }

    private function formatOrderNotes($request)
    {
        $notes = [];
        $notes[] = "Họ tên: " . $request->fullname;
        $notes[] = "SĐT: " . $request->phone_number;
        if ($request->email) {
            $notes[] = "Email: " . $request->email;
        }
        $notes[] = "Địa chỉ: " . $request->address;
        $notes[] = "Vận chuyển: " . ($request->shipping_method === 'express' ? 'Giao hàng nhanh' : 'Giao hàng tiêu chuẩn');
        $notes[] = "Thanh toán: " . $this->getPaymentMethodText($request->payment_method);

        if ($request->note) {
            $notes[] = "Ghi chú: " . $request->note;
        }

        return implode("\n", $notes);
    }

    private function getPaymentMethodText($method)
    {
        switch ($method) {
            case 'cod':
                return 'Thanh toán khi nhận hàng (COD)';
            case 'bank_transfer':
                return 'Chuyển khoản ngân hàng';
            case 'cash':
                return 'Thanh toán tiền mặt';
            case 'momo':
                return 'Thanh toán qua MoMo';
            case 'vnpay':
                return 'Thanh toán qua VNPay';
            default:
                return 'Không xác định';
        }
    }

    private function removeFromCart($jewelryId)
    {
        $cart = Session::get('cart', []);
        if (isset($cart[$jewelryId])) {
            unset($cart[$jewelryId]);
            Session::put('cart', $cart);
        }
    }
}