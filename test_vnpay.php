<?php
require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$tmnCode = "2QXUI4B4";
$hashSecret = "BQOQGRMTZRQPQPBBHWEJZAZYEKRRNWSM";

$vnp_Url = "https://sandbox.vnpayment.vn/paymentv2/vpcpay.html";
$vnp_ReturnUrl = "http://localhost/return";

$inputData = array(
    "vnp_Version" => "2.1.0",
    "vnp_TmnCode" => $tmnCode,
    "vnp_Amount" => 10000000,
    "vnp_Command" => "pay",
    "vnp_CreateDate" => date('YmdHis'),
    "vnp_CurrCode" => "VND",
    "vnp_IpAddr" => "127.0.0.1",
    "vnp_Locale" => "vn",
    "vnp_OrderInfo" => "Test",
    "vnp_OrderType" => "other",
    "vnp_ReturnUrl" => $vnp_ReturnUrl,
    "vnp_TxnRef" => "999_" . time(),
);
ksort($inputData);
$query = "";
$i = 0;
$hashdata = "";
foreach ($inputData as $key => $value) {
    if ($i == 1) {
        $hashdata .= '&' . urlencode($key) . "=" . urlencode($value);
    } else {
        $hashdata .= urlencode($key) . "=" . urlencode($value);
        $i = 1;
    }
    $query .= urlencode($key) . "=" . urlencode($value) . '&';
}
$vnp_Url = $vnp_Url . "?" . $query;
$vnpSecureHash = hash_hmac('sha512', $hashdata, $hashSecret);
$vnp_Url .= 'vnp_SecureHash=' . $vnpSecureHash;

echo "URL: " . $vnp_Url . "\n";

$ch = curl_init($vnp_Url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
$response = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP Code: " . $httpcode . "\n";
if ($httpcode == 200 || $httpcode == 302) {
    if (strpos($response, 'code=70') !== false || strpos($response, 'Sai chữ ký') !== false) {
        echo "FAILED: Sai chữ ký detected!\n";
    } else {
        echo "SUCCESS! Valid VNPAY response!\n";
    }
} else {
    echo "FAILED with code: " . $httpcode . "\n";
}
