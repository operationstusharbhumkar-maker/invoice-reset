<?php
// FORCE SHOW ERRORS
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (!file_exists('vendor/autoload.php')) {
    die("<h1 style='color:red;text-align:center;margin-top:50px;'>❌ VENDOR FOLDER MISSING!<br><br><small>Run in terminal: <code>composer require dompdf/dompdf phpmailer/phpmailer</code></small></h1>");
}

require 'config.php';
require 'vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use Dompdf\Dompdf;
use Dompdf\Options;

// Base URL for PDF
define('BASE_URL', (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['REQUEST_URI']), '/'));

// ✅ Google Forms Link
define('GOOGLE_FORM_LINK', 'https://docs.google.com/forms/d/e/1FAIpQLSfoR4hQ7Tg0OTnUN8OeYKlyTzZGSR8T0hS61Brphe7Q-HRVYA/viewform');

 $payment_id = $_GET['payment_id'] ?? 'N/A';
 $ref_id = $_GET['ref_id'] ?? 'N/A';

// ===== 1. VERIFY PAYMENT =====
 $isVerified = false;
 $razorpayDebug = "No API call made";

if ($payment_id === 'MANUAL_QR') {
    $isVerified = true;
    $razorpayDebug = "Manual QR Payment";
} elseif ($payment_id !== 'N/A') {
    $ch = curl_init("https://api.razorpay.com/v1/payments/" . $payment_id);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT => 10
    ]);
    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($curlError) {
        $razorpayDebug = "❌ cURL Error: " . $curlError;
    } else {
        $paymentData = json_decode($response, true);
        $razorpayDebug = "HTTP $httpCode | Status: " . ($paymentData['status'] ?? 'NONE');
        if ($httpCode === 200 && isset($paymentData['status'])) {
            $isVerified = in_array($paymentData['status'], ['captured', 'authorized']);
        }
    }
}

// ===== 2. FETCH CUSTOMER =====
 $customer = null;
if ($ref_id !== 'N/A') {
    $url = SUPABASE_URL . '/rest/v1/customers?ref_id=eq.' . urlencode($ref_id) . '&select=*';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . SUPABASE_ANON_KEY,
            'Authorization: Bearer ' . SUPABASE_ANON_KEY
        ],
        CURLOPT_SSL_VERIFYPEER => false
    ]);
    $result = json_decode(curl_exec($ch), true);
    curl_close($ch);
    if (!empty($result)) $customer = $result[0];
}

// ===== 3. UPDATE SUPABASE =====
if ($ref_id !== 'N/A') {
    $updateData = [
        "payment_id" => $payment_id,
        "payment_status" => $isVerified ? "paid" : "unverified",
        "paid_at" => date('Y-m-d H:i:s')
    ];
    $url = SUPABASE_URL . '/rest/v1/customers?ref_id=eq.' . urlencode($ref_id);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH',
        CURLOPT_POSTFIELDS => json_encode($updateData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'apikey: ' . SUPABASE_ANON_KEY,
            'Authorization: Bearer ' . SUPABASE_ANON_KEY,
            'Prefer: return=minimal'
        ],
        CURLOPT_SSL_VERIFYPEER => false
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// ===== 4. GENERATE INVOICE NO & SEND EMAIL + WHATSAPP =====
 $emailStatus = "Skipped";
 $whatsappStatus = "Skipped";
 $invoiceNo = '';

if ($customer && $isVerified) {
    // Generate Batch-Date-Wise Invoice Number (e.g., 27JUL-0001)
    $batchDate = !empty($customer['batch_date']) ? $customer['batch_date'] : date('Y-m-d');
    $invoiceNo = generateInvoiceNumber($batchDate);
    
    // Save mapping so invoice.php knows which number belongs to which ref_id
    $mapFile = __DIR__ . '/invoice_map.json';
    $map = file_exists($mapFile) ? json_decode(file_get_contents($mapFile), true) : [];
    $map[$ref_id] = $invoiceNo;
    file_put_contents($mapFile, json_encode($map, JSON_PRETTY_PRINT));
    
    // Send Email with PDF
    $emailStatus = sendInvoiceEmail($customer, $ref_id, $invoiceNo);
    
    // Send WhatsApp with Invoice Link + Google Forms Link
    $whatsappStatus = sendWhatsAppInvoice($customer, $payment_id, $invoiceNo);
}

// =============================================
// BATCH DATE WISE INVOICE NUMBER GENERATOR
// =============================================
function generateInvoiceNumber($batchDate) {
    $prefix = strtoupper(date('dM', strtotime($batchDate))); 
    
    $counterFile = __DIR__ . '/invoice_counters.json';
    $invoiceNo = 'ERROR-0001';
    
    $fp = fopen($counterFile, 'c+');
    if (flock($fp, LOCK_EX)) {
        $counters = [];
        $contents = stream_get_contents($fp);
        
        if (!empty($contents)) {
            $counters = json_decode($contents, true);
        }
        
        if (!isset($counters[$prefix])) {
            $counters[$prefix] = 0;
        }
        
        $counters[$prefix]++;
        $num = $counters[$prefix];
        
        $formattedNum = str_pad($num, 4, '0', STR_PAD_LEFT);
        $invoiceNo = $prefix . '-' . $formattedNum;
        
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($counters, JSON_PRETTY_PRINT));
        
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    
    return $invoiceNo;
}

// =============================================
// GENERATE PDF FUNCTION
// =============================================
function generateInvoicePDF($customer, $ref_id, $invoiceNo) {
    $baseUrl = BASE_URL;
    $invoiceUrl = $baseUrl . '/invoice.php?ref_id=' . urlencode($ref_id);

    $ch = curl_init($invoiceUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true
    ]);
    $invoiceHtml = curl_exec($ch);
    curl_close($ch);

    if (empty($invoiceHtml)) return null;

    preg_match('/<div class="invoice">(.*?)<\/div>\s*<div style="/s', $invoiceHtml, $matches);
    $cleanHtml = $matches[1] ?? $invoiceHtml;

    $topSpacePx    = 60; 
    $leftSpacePx   = 30; 
    $rightSpacePx  = 30; 

    $pdfHtml = '<!DOCTYPE html><html><head><meta charset="utf-8"><base href="' . $baseUrl . '/"><style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: "Times New Roman", serif; background: #fff; padding: 0; margin: 0; }
    .pdf-wrapper { padding: ' . $topSpacePx . 'px ' . $rightSpacePx . 'px 0 ' . $leftSpacePx . 'px; }
    .invoice { width: 100%; margin: 0; background: #fff; border: 1px solid #000; }
    .invoice .logo { width: 10%; }
    table { width: 100%; border-collapse: collapse; }
    td, th { border: 1px solid #000; padding: 4px; vertical-align: top; font-size: 12px; }
    .no-border { border: none !important; }
    .center { text-align: center; }
    .right { text-align: right; }
    .bold { font-weight: bold; }
    .logo { width: 45px; }
    .terms { padding: 10px; font-size: 10px; line-height: 1.5; }
    .terms ol { margin-left: 18px; }
    .signature-space { height: 70px; }
    .terms-block { padding: 10px; font-size: 12px; line-height: 1.5; }
    .terms-block .section-title { font-weight: bold; font-size: 12px; text-transform: uppercase; }
    .terms-block em { display: block; margin: 4px 0 8px 0; }
    .terms-block ol { margin-left: 18px; padding-left: 0; }
    .terms-block li { margin-bottom: 4px; text-align: justify; }
    </style></head><body><div class="pdf-wrapper">' . $cleanHtml . '</div></body></html>';

    try {
        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('dpi', 150);
        
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($pdfHtml);
        $dompdf->setPaper('A5', 'portrait');
        $dompdf->render();
        return $dompdf->output();
    } catch (Exception $e) {
        return null;
    }
}

// =============================================
// EMAIL WITH PDF ATTACHMENT
// =============================================
function sendInvoiceEmail($customer, $ref_id, $invoiceNo) {
    $name = $customer['full_name'];
    $email = $customer['email'];
    $course = $customer['course_name'];
    $amount = $customer['amount'];
    $batch = !empty($customer['batch_date']) ? date('d M. Y', strtotime($customer['batch_date'])) : 'N/A';

    $pdfContent = generateInvoicePDF($customer, $ref_id, $invoiceNo);
    if (empty($pdfContent)) return "❌ PDF failed";

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->Port       = SMTP_PORT;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USERNAME;
        $mail->Password   = SMTP_PASSWORD;
        $mail->SMTPSecure = SMTP_SECURE;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($email, $name);

        $mail->isHTML(true);
        $mail->Subject = 'Tax Invoice ' . $invoiceNo . ' | Tushar Bhumkar Institute Pvt Ltd';

        $mail->Body = "
<html>
<body style='font-family: Arial, sans-serif; color: #333;'>
    <p>Dear <strong>{$name}</strong>,</p>
    <p>Thank you for enrolling in <strong>{$course}</strong>.</p>
    <p>Please find your tax invoice attached.</p>
    <table cellpadding='8' cellspacing='0' border='1' style='border-collapse: collapse;'>
        <tr><td><strong>Course</strong></td><td>{$course}</td></tr>
        <tr><td><strong>Batch</strong></td><td>{$batch}</td></tr>
        <tr><td><strong>Amount</strong></td><td>₹{$amount}</td></tr>
        <tr><td><strong>Invoice No.</strong></td><td>{$invoiceNo}</td></tr>
    </table>
    <p>Regards,<br><strong>Tushar Bhumkar Institute Pvt Ltd</strong></p>
</body>
</html>";

        $mail->addStringAttachment($pdfContent, 'Invoice_' . str_replace([' ', '-'], '', $invoiceNo) . '.pdf', 'base64', 'application/pdf');
        $mail->send();
        return "✅ Sent with PDF!";
    } catch (Exception $e) {
        return "❌ " . $mail->ErrorInfo;
    }
}

// =============================================
// ✅ WHATSAPP - INVOICE LINK + GOOGLE FORMS LINK
// =============================================
function sendWhatsAppInvoice($customer, $payment_id, $invoiceNo) {
    $name = $customer['full_name'];
    $course = $customer['course_name'];
    $amount = $customer['amount'];
    $ref_id = $customer['ref_id'];
    $batch = !empty($customer['batch_date']) ? date('d M. Y', strtotime($customer['batch_date'])) : 'TBD';
    
    $logFile = __DIR__ . '/whatsapp_debug.log';
    
    // Clean mobile to strictly 10 digits
    $mobile = preg_replace('/\D/', '', $customer['mobile']);
    
    if (strlen($mobile) === 12 && substr($mobile, 0, 2) === '91') {
        $mobile = substr($mobile, -10);
    } elseif (strlen($mobile) === 11) {
        $mobile = substr($mobile, -10);
    }
    
    // ✅ Both links
    $invoiceLink = BASE_URL . '/invoice.php?ref_id=' . urlencode($ref_id);
    $formLink = GOOGLE_FORM_LINK;
    
    $payload = [
        "phoneNumber" => $mobile,
        "countryCode" => "+91",
        "callbackData" => $ref_id,
        "type" => "Template",
        "template" => [
            "name" => "_invoice_with_link",
            "languageCode" => "en",
            "bodyValues" => [
                $name,
                $course,
                "₹" . $amount,
                $invoiceNo,
                $batch,
                $invoiceLink,   // ✅ 6th: Invoice link
                $formLink       // ✅ 7th: Google Forms link
            ]
        ]
    ];

    file_put_contents($logFile, date('Y-m-d H:i:s') . " Payload: " . json_encode($payload, JSON_PRETTY_PRINT) . "\n\n", FILE_APPEND);

    $ch = curl_init("https://api.interakt.ai/v1/public/message/");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Basic ' . INTERAKT_API_KEY
        ],
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT => 15
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    file_put_contents($logFile, date('Y-m-d H:i:s') . " Response (HTTP $httpCode): " . $response . "\n\n", FILE_APPEND);
    
    if ($error) {
        return "❌ cURL: " . $error;
    }
    
    if ($httpCode === 200 || $httpCode === 201) {
        return "✅ Sent!";
    }
    
    $responseData = json_decode($response, true);
    $errorMsg = $responseData['message'] ?? json_encode($responseData);
    return "❌ " . $errorMsg;
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>Payment Successful</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', 'Segoe UI', Arial, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .card {
            background: white;
            border-radius: 16px;
            padding: 40px;
            max-width: 500px;
            width: 100%;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            text-align: center;
        }
        .icon {
            width: 80px; height: 80px; background: #22c55e; border-radius: 50%;
            display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;
        }
        .icon svg { width: 40px; height: 40px; fill: white; }
        h1 { color: #1a1a1a; font-size: 24px; margin-bottom: 8px; }
        .details {
            background: #f8f9fa; border-radius: 10px; padding: 20px;
            margin-bottom: 20px; text-align: left;
        }
        .detail-row {
            display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee;
        }
        .detail-row:last-child { border-bottom: none; }
        .detail-label { color: #888; font-size: 14px; }
        .detail-value { color: #333; font-weight: 600; font-size: 14px; }
        .verified { color: #22c55e; }
        .unverified { color: #f59e0b; }
        .btn {
            display: inline-block; padding: 12px 30px; background: #4f46e5; color: white;
            text-decoration: none; border-radius: 10px; font-weight: 600; margin-top: 10px;
            transition: background 0.2s;
        }
        .btn:hover { background: #4338ca; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon">
            <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
        </div>
        
        <h1>Payment Successful! 🎉</h1>
        
        <div class="details">
            <div class="detail-row">
                <span class="detail-label">Payment ID</span>
                <span class="detail-value"><?php echo $payment_id; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Reference ID</span>
                <span class="detail-value"><?php echo $ref_id; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Name</span>
                <span class="detail-value"><?php echo $customer['full_name'] ?? 'N/A'; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Course</span>
                <span class="detail-value"><?php echo $customer['course_name'] ?? 'N/A'; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Batch</span>
                <span class="detail-value"><?php echo !empty($customer['batch_date']) ? date('d M. Y', strtotime($customer['batch_date'])) : 'N/A'; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Amount</span>
                <span class="detail-value">₹<?php echo $customer['amount'] ?? 'N/A'; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Verification</span>
                <span class="detail-value <?php echo $isVerified ? 'verified' : 'unverified'; ?>">
                    <?php echo $isVerified ? '✅ Verified' : '⚠️ Unverified'; ?>
                </span>
            </div>
        </div>
        <!-- <a href="invoice.php?ref_id=<?php echo $ref_id; ?>" class="btn" style="background:#22c55e; margin-right:10px;">📄 View Invoice</a> -->
        <a href="index.php" class="btn">← Back to Home</a>
    </div>
</body>
</html>