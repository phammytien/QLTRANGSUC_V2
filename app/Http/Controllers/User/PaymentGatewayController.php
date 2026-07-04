<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\Order;

class PaymentGatewayController extends Controller
{
    public function processMoMoPayment(Request $request)
    {
        $endpoint    = "https://test-payment.momo.vn/v2/gateway/api/create";

        // Key test chính thức từ MoMo
        $partnerCode = "MOMOBKUN20180529";
        $accessKey   = "klm05TvNBzhg7h7j";
        $secretKey   = "at67qH6mk8w5Y1nAyMoYKMWACiEi2bsa";

        $orderId     = (string) $request->order_id;
        $amount      = (string) $request->amount;
        $orderInfo   = "Thanh toán đơn hàng #" . $orderId;
        $redirectUrl = route('payment.momo.callback'); // Client redirect
        $ipnUrl      = route('payment.momo.notify');   // Server notify
        $requestId   = (string) time();
        $requestType = "captureWallet";
        $extraData   = ""; // có thể thêm mã hóa user_id, token...

        // Chuẩn bị raw hash
        $rawHash = "accessKey=" . $accessKey .
            "&amount=" . $amount .
            "&extraData=" . $extraData .
            "&ipnUrl=" . $ipnUrl .
            "&orderId=" . $orderId .
            "&orderInfo=" . $orderInfo .
            "&partnerCode=" . $partnerCode .
            "&redirectUrl=" . $redirectUrl .
            "&requestId=" . $requestId .
            "&requestType=" . $requestType;

        $signature = hash_hmac("sha256", $rawHash, $secretKey);

        $payload = [
            'partnerCode' => $partnerCode,
            'partnerName' => "MoMo Test",
            'storeId'     => "TestStore",
            'requestId'   => $requestId,
            'amount'      => $amount,
            'orderId'     => $orderId,
            'orderInfo'   => $orderInfo,
            'redirectUrl' => $redirectUrl,
            'ipnUrl'      => $ipnUrl,
            'lang'        => 'vi',
            'extraData'   => $extraData,
            'requestType' => $requestType,
            'signature'   => $signature,
        ];

        $response = Http::post($endpoint, $payload);

        if ($response->successful()) {
            $result = $response->json();
            if (!empty($result['payUrl'])) {
                return redirect()->away($result['payUrl']);
            }
        }

        return redirect()->route('home')
            ->with('error', 'Không thể kết nối MoMo, vui lòng thử lại sau.');
    }

    /**
     * MoMo redirect về sau khi thanh toán (người dùng thấy trang này)
     */
    public function momoCallback(Request $request)
    {
        if ($request->resultCode == 0) {
            // update trạng thái đơn hàng
            Order::where('id', $request->orderId)
                ->update(['status' => 'đã thanh toán']);

            return redirect()->route('home')
                ->with('success', 'Thanh toán MoMo thành công!');
        }

        return redirect()->route('home')
            ->with('error', 'Thanh toán MoMo thất bại!');
    }

    /**
     * MoMo notify server-to-server (không hiển thị cho user)
     */
    public function momoNotify(Request $request)
    {
        if ($request->resultCode == 0) {
            Order::where('id', $request->orderId)
                ->update(['status' => 'đã thanh toán']);
        }

        // luôn trả JSON cho MoMo
        return response()->json(['success' => true]);
    }
}