<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'config.php';

// ===== FORMAT API KEY CORRECTLY =====
function getInteraktAuthHeader() {
    $apiKey = INTERAKT_API_KEY;
    
    // // If already base64 encoded
    // if (preg_match('/^[a-zA-Z0-9+\/=]+$/', $apiKey) && strlen($apiKey) > 20) {
    //     $decoded = base64_decode($apiKey, true);
    //     if ($decoded !== false && strpos($decoded, ':') !== false) {
    //         return 'Basic ' . $apiKey;
    //     }
    // }
    
    // Encode with colon
    return 'Basic ' . base64_encode($apiKey . ':');
}

// ===== TEST 1: CHECK API KEY =====
echo "<h2>🧪 WhatsApp API Test</h2>";
echo "<h3>Test 1: API Key</h3>";

 $authHeader = getInteraktAuthHeader();
echo "<pre>";
echo "Raw Key: " . substr(INTERAKT_API_KEY, 0, 10) . "...\n";
echo "Auth Header: " . $authHeader . "\n";
echo "</pre>";

// ===== TEST 2: CHECK PDF URL =====
echo "<h3>Test 2: PDF URL Accessibility</h3>";

 $testPdfUrl = "https://" . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['REQUEST_URI']), '/') . "/invoices/";

 $ch = curl_init($testPdfUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT => 5,
    CURLOPT_NOBODY => true
]);
curl_exec($ch);
 $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "<pre>";
echo "URL: $testPdfUrl\n";
echo "HTTP Status: $httpCode\n";
echo "Is HTTPS: " . (strpos($testPdfUrl, 'https://') === 0 ? 'YES ✅' : 'NO ❌') . "\n";
echo "</pre>";

if ($httpCode !== 200) {
    echo "<p style='color:red;'>⚠️ Invoices folder not accessible. Make sure you have at least one invoice generated first.</p>";
}

// ===== TEST 3: SEND TEST MESSAGE (CHANGE NUMBER!) =====
echo "<h3>Test 3: Send Test WhatsApp</h3>";

 $testMobile = "91XXXXXXXXXX"; // ⚠️ CHANGE TO YOUR NUMBER!
 $testName = "Test User";
 $testCourse = "Web Development";
 $testAmount = "₹5000";
 $testInvoice = "S - 001";
 $testBatch = "15 Jan. 2025";

// First try with a simple text template (create this in Interakt if needed)
 $payload = [
    "phoneNumber" => $testMobile,
    "callbackData" => "test_" . time(),
    "type" => "Template",
    "template" => [
        "name" => "invoice_document",
        "languageCode" => "en",
        "headerValues" => [
            [
                "type" => "document",
                "url" => "https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf", // Test PDF
                "filename" => "Test_Invoice.pdf"
            ]
        ],
        "bodyValues" => [
            $testName,
            $testCourse,
            $testAmount,
            $testInvoice,
            $testBatch
        ]
    ]
];

echo "<p><strong>Sending to:</strong> $testMobile</p>";
echo "<p><strong>Template:</strong> invoice_document</p>";
echo "<p><strong>Payload:</strong></p><pre>" . json_encode($payload, JSON_PRETTY_PRINT) . "</pre>";

 $ch = curl_init("https://api.interakt.ai/v1/public/message/");
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: ' . $authHeader
    ],
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT => 15
]);

 $response = curl_exec($ch);
 $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
 $curlError = curl_error($ch);
curl_close($ch);

echo "<h3>Result:</h3>";
echo "<div style='padding:15px; background:" . ($httpCode >= 200 && $httpCode < 300 ? '#d4edda' : '#f8d7da') . "; border-radius:8px;'>";
echo "<strong>HTTP Code:</strong> $httpCode<br>";
if ($curlError) {
    echo "<strong>cURL Error:</strong> " . htmlspecialchars($curlError) . "<br>";
}
echo "<strong>Response:</strong><pre>" . htmlspecialchars($response) . "</pre>";
echo "</div>";

// ===== ERROR EXPLANATIONS =====
echo "<h3>Common Errors & Solutions:</h3>";
echo "<table border='1' cellpadding='10' style='border-collapse:collapse; width:100%;'>";
echo "<tr><th>Error Message</th><th>Solution</th></tr>";
echo "<tr><td>Invalid API key</td><td>Copy API key from Interakt Dashboard → Settings → API Keys</td></tr>";
echo "<tr><td>Template not found</td><td>Template name must be exactly <code>invoice_document</code> (lowercase)</td></tr>";
echo "<tr><td>Template not approved</td><td>Go to Interakt → Templates → Wait for WhatsApp approval</td></tr>";
echo "<tr><td>Invalid phone number</td><td>Must be 12 digits with country code: <code>919XXXXXXXXX</code></td></tr>";
echo "<tr><td>Media download failed</td><td>PDF URL must be HTTPS and publicly accessible</td></tr>";
echo "<tr><td>Header parameter mismatch</td><td>Template header must be set to <strong>Document</strong> type</td></tr>";
echo "</table>";
?>