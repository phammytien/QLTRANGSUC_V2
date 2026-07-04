<?php

return [
    'vnp_TmnCode' => env('VNP_TMN_CODE', ''), // Mã website tại VNPay
    'vnp_HashSecret' => env('VNP_HASH_SECRET', ''), // Chuỗi bí mật
    'vnp_Url' => env('VNP_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'), // URL thanh toán VNPay (sandbox)
    'vnp_ReturnUrl' => env('VNP_RETURN_URL', 'http://localhost:8000/checkout/vnpay/callback'), // URL trả về sau thanh toán
    'vnp_ApiUrl' => env('VNP_API_URL', 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'),
    'vnp_Version' => '2.1.0',
    'vnp_Command' => 'pay',
    'vnp_CurrCode' => 'VND',
    'vnp_Locale' => 'vn',
];