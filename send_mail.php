<?php
/**
 * PrimeFPrint Secure Mail & Google reCAPTCHA Handler
 * --------------------------------------------------
 * Handles submissions from:
 *  - contact_inquiry (index.html - Confidential Inquiry form)
 *  - callback_modal  (All pages  - Request Immediate Callback modal)
 *  - pcc_booking     (service_pcc.html   - Schedule In-Person PCC Fingerprinting)
 *  - finra_booking   (service_finra.html - Schedule In-Person FINRA Fingerprinting)
 *
 * CONFIGURATION INSTRUCTIONS:
 *  1. Confirm MAIL_TO and MAIL_FROM match your hosting domain (e.g. info@primefprint.in).
 *  2. To enable Google reCAPTCHA:
 *     - Set RECAPTCHA_ENABLED to true
 *     - Paste your Google reCAPTCHA Secret Key into RECAPTCHA_SECRET_KEY
 *     - Set RECAPTCHA_MODE to 'v2' (Checkbox) or 'v3' (Score-based)
 *     - Also update siteKey & enabled=true inside js/form-mailer.js
 *  3. (Optional) If your host blocks native PHP mail(), set USE_SMTP to true,
 *     upload PHPMailer into ./vendor/ (or ./phpmailer/), and fill in SMTP_* settings.
 */

declare(strict_types=1);

// =========================================================================
// 1. MAIL & SECURITY CONFIGURATION (UPDATE THESE VALUES ON DEPLOYMENT)
// =========================================================================
define('MAIL_TO',        'info@primefprint.in');
define('MAIL_FROM',      'noreply@primefprint.in'); // Must belong to your domain to prevent spam-filtering
define('MAIL_FROM_NAME', 'PrimeFPrint Website Desk');
define('MAIL_CC',        ''); // Optional: comma-separated CC email(s), or leave blank

// Google reCAPTCHA Configuration (v2 Checkbox or v3)
define('RECAPTCHA_ENABLED',      false); // Change to true after adding keys
define('RECAPTCHA_MODE',         'v2');  // 'v2' or 'v3'
define('RECAPTCHA_SECRET_KEY',   'YOUR_RECAPTCHA_SECRET_KEY_HERE');
define('RECAPTCHA_V3_MIN_SCORE', 0.5);

// Optional SMTP Configuration (requires PHPMailer in ./vendor/autoload.php or ./phpmailer/src/)
define('USE_SMTP',   false);
define('SMTP_HOST',  'smtp.hostinger.com');
define('SMTP_PORT',  465);        // 465 for 'ssl', 587 for 'tls'
define('SMTP_SECURE','ssl');      // 'ssl' or 'tls'
define('SMTP_USER',  'noreply@primefprint.in');
define('SMTP_PASS',  'YOUR_EMAIL_PASSWORD_HERE');

// Allowed hostnames for Origin / Referer protection (leave empty array to skip check)
define('ALLOWED_HOSTS', [
    'primefprint.in',
    'www.primefprint.in',
    'localhost',
    '127.0.0.1',
]);

// Basic IP Rate Limiting (max submissions per IP within time window)
define('RATE_LIMIT_MAX',        6);
define('RATE_LIMIT_WINDOW_SEC', 600); // 10 minutes

// =========================================================================
// 2. SECURITY HEADERS & REQUEST GUARD
// =========================================================================
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

$isAjax = (
    (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (!empty($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
);

function respond(bool $ok, string $message, int $statusCode = 200, string $redirectBack = ''): void
{
    global $isAjax;

    if ($isAjax) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok'      => $ok,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Standard non-AJAX form fallback: redirect back cleanly with status query param
    $fallbackPage = 'index.html';
    if ($redirectBack !== '' && preg_match('/^[a-zA-Z0-9_\-\.]+\.html$/', $redirectBack)) {
        $fallbackPage = $redirectBack;
    }

    if (!headers_sent()) {
        $statusParam = $ok ? 'success' : 'error';
        header('Location: ' . $fallbackPage . '?mail_status=' . $statusParam . '&mail_msg=' . urlencode($message));
        exit;
    }

    http_response_code($statusCode);
    echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(false, 'Method not allowed.', 405);
}

// Check Origin / Referer host if provided
$allowedHosts = ALLOWED_HOSTS;
if (!empty($allowedHosts)) {
    $originHeader = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($originHeader !== '') {
        $parsedHost = strtolower((string) parse_url($originHeader, PHP_URL_HOST));
        if ($parsedHost !== '' && !in_array($parsedHost, $allowedHosts, true)) {
            respond(false, 'Unauthorized request origin.', 403);
        }
    }
}

$sourcePage = clean_single_line($_POST['source_page'] ?? 'index.html', 60);

// =========================================================================
// 3. HONEYPOT & RATE LIMITING
// =========================================================================
// Bots often fill hidden fields; return silent success without sending email
if (!empty($_POST['website_url'])) {
    respond(true, 'Thank you! Your request has been received.', 200, $sourcePage);
}

$clientIp = get_client_ip();
if (!check_rate_limit($clientIp, RATE_LIMIT_MAX, RATE_LIMIT_WINDOW_SEC)) {
    respond(
        false,
        'Too many requests submitted from your network. Please wait a few minutes or call +91 94418 21998.',
        429,
        $sourcePage
    );
}

// =========================================================================
// 4. GOOGLE RECAPTCHA VERIFICATION
// =========================================================================
if (RECAPTCHA_ENABLED) {
    if (RECAPTCHA_SECRET_KEY === '' || RECAPTCHA_SECRET_KEY === 'YOUR_RECAPTCHA_SECRET_KEY_HERE') {
        respond(false, 'Security check is not configured on the server yet.', 500, $sourcePage);
    }

    $recaptchaToken = trim((string) ($_POST['g-recaptcha-response'] ?? ''));
    if ($recaptchaToken === '') {
        respond(false, 'Please complete the reCAPTCHA verification before submitting.', 400, $sourcePage);
    }

    $verifyResult = verify_google_recaptcha($recaptchaToken, RECAPTCHA_SECRET_KEY, $clientIp);
    if (!$verifyResult['ok']) {
        respond(false, $verifyResult['message'], 400, $sourcePage);
    }
}

// =========================================================================
// 5. INPUT SANITIZATION & VALIDATION
// =========================================================================
$formType = clean_single_line($_POST['form_type'] ?? 'contact_inquiry', 40);
$allowedFormTypes = ['contact_inquiry', 'callback_modal', 'pcc_booking', 'finra_booking'];
if (!in_array($formType, $allowedFormTypes, true)) {
    $formType = 'contact_inquiry';
}

$fullName      = clean_single_line($_POST['full_name'] ?? '', 120);
$phone         = clean_single_line($_POST['phone'] ?? '', 30);
$emailRaw      = clean_single_line($_POST['email'] ?? '', 160);
$service       = clean_single_line($_POST['service'] ?? '', 120);
$country       = clean_single_line($_POST['country'] ?? '', 140);
$purpose       = clean_single_line($_POST['purpose'] ?? '', 140);
$preferredSlot = clean_single_line($_POST['preferred_slot'] ?? '', 60);
$employerName  = clean_single_line($_POST['employer_name'] ?? '', 160);
$batchType     = clean_single_line($_POST['batch_type'] ?? '', 100);
$crdNumber     = clean_single_line($_POST['crd_number'] ?? '', 60);
$messageBody   = clean_multiline($_POST['message'] ?? '', 2500);

$nameLen = function_exists('mb_strlen') ? mb_strlen($fullName, 'UTF-8') : strlen($fullName);
if ($fullName === '' || $nameLen < 2) {
    respond(false, 'Please enter your full name.', 400, $sourcePage);
}

if ($phone === '' || !preg_match('/^[0-9+\-\s().]{7,25}$/', $phone)) {
    respond(false, 'Please enter a valid phone or WhatsApp number.', 400, $sourcePage);
}

$validatedEmail = '';
if ($emailRaw !== '') {
    $filtered = filter_var($emailRaw, FILTER_VALIDATE_EMAIL);
    if ($filtered === false) {
        respond(false, 'Please enter a valid email address.', 400, $sourcePage);
    }
    $validatedEmail = $filtered;
}

// Form-specific required fields
switch ($formType) {
    case 'contact_inquiry':
        if ($validatedEmail === '') {
            respond(false, 'Please enter a valid email address.', 400, $sourcePage);
        }
        if ($country === '') {
            respond(false, 'Please specify the Case Type / Country.', 400, $sourcePage);
        }
        $formTitle = 'Confidential Consultation Inquiry';
        break;

    case 'callback_modal':
        if ($service === '' || $country === '') {
            respond(false, 'Please select a service and target country.', 400, $sourcePage);
        }
        $formTitle = 'Immediate Callback Request';
        break;

    case 'pcc_booking':
        if ($country === '' || $purpose === '' || $preferredSlot === '') {
            respond(false, 'Please fill in destination country, PCC purpose, and preferred time slot.', 400, $sourcePage);
        }
        $formTitle = 'In-Person PCC Appointment Request';
        break;

    case 'finra_booking':
        if ($employerName === '' || $batchType === '' || $preferredSlot === '') {
            respond(false, 'Please fill in employer/firm name, appointment type, and preferred time slot.', 400, $sourcePage);
        }
        $formTitle = 'FINRA Fingerprinting Appointment Request';
        break;
}

// =========================================================================
// 6. BUILD SAFE HTML & PLAIN-TEXT EMAIL PAYLOAD
// =========================================================================
$tz = new DateTimeZone('Asia/Kolkata');
$submittedAt = (new DateTimeImmutable('now', $tz))->format('d M Y, h:i A T');

$details = [
    'Request Type'   => $formTitle,
    'Applicant Name' => $fullName,
    'Phone/WhatsApp' => $phone,
];

if ($validatedEmail !== '') $details['Email Address']       = $validatedEmail;
if ($service !== '')        $details['Required Service']    = format_service_label($service);
if ($country !== '')        $details['Country / Case Type'] = $country;
if ($purpose !== '')        $details['PCC Purpose']         = format_purpose_label($purpose);
if ($employerName !== '')   $details['Employer / Firm']     = $employerName;
if ($batchType !== '')      $details['Appointment Scope']   = format_batch_label($batchType);
if ($crdNumber !== '')      $details['FINRA CRD Number']    = $crdNumber;
if ($preferredSlot !== '')  $details['Preferred Slot']      = str_replace('T', ' ', $preferredSlot);
if ($messageBody !== '')    $details['Message / Notes']     = $messageBody;

$details['Source Page']  = $sourcePage;
$details['Submitted At'] = $submittedAt;
$details['Client IP']    = $clientIp;

$subject = sprintf('[PrimeFPrint] %s - %s', $formTitle, $fullName);
// Guarantee zero CR/LF inside Subject
$subject = preg_replace('/[\r\n]+/', ' ', $subject);

// Build HTML body
$rowsHtml = '';
$plainLines = ["=== $formTitle ===", ""];
foreach ($details as $label => $value) {
    $safeLabel = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeVal   = nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    $rowsHtml .= "<tr>
        <td style=\"padding:10px 14px;border-bottom:1px solid #e2e8f0;font-weight:700;color:#1a3150;width:36%;vertical-align:top;background:#f8fafc;\">{$safeLabel}</td>
        <td style=\"padding:10px 14px;border-bottom:1px solid #e2e8f0;color:#0f172a;vertical-align:top;\">{$safeVal}</td>
    </tr>";
    $plainLines[] = $label . ': ' . $value;
}

$htmlBody = '<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</title></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
  <div style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #cbd5e1;box-shadow:0 4px 16px rgba(15,23,42,0.06);">
    <div style="background:#1a3150;padding:22px 26px;color:#ffffff;">
      <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#93c5fd;font-weight:700;">PrimeFPrint Lead Notification</div>
      <h2 style="margin:6px 0 0;font-size:20px;font-weight:700;color:#ffffff;">' . htmlspecialchars($formTitle, ENT_QUOTES, 'UTF-8') . '</h2>
    </div>
    <div style="padding:24px 26px;">
      <table style="width:100%;border-collapse:collapse;border:1px solid #e2e8f0;border-radius:8px;font-size:14px;">
        ' . $rowsHtml . '
      </table>
      <p style="margin:20px 0 0;font-size:12px;color:#64748b;">Sent securely from PrimeFPrint website booking form.</p>
    </div>
  </div>
</body>
</html>';

$plainBody = implode("\r\n", $plainLines);

// =========================================================================
// 7. SEND EMAIL (SMTP VIA PHPMAILER IF ENABLED, OTHERWISE NATIVE PHP mail())
// =========================================================================
$sent = false;
$errorNote = '';

if (USE_SMTP) {
    $smtpResult = send_via_phpmailer($subject, $htmlBody, $plainBody, $validatedEmail, $fullName);
    $sent = $smtpResult['ok'];
    $errorNote = $smtpResult['error'];
} else {
    $sent = send_via_native_mail($subject, $htmlBody, $validatedEmail, $fullName);
    if (!$sent) {
        $errorNote = 'Server mail() could not dispatch the email. Please check PHP mail/SMTP settings.';
    }
}

if ($sent) {
    respond(
        true,
        'Thank you, ' . $fullName . '! Your request has been sent successfully. Our specialists will contact you shortly.',
        200,
        $sourcePage
    );
}

respond(
    false,
    $errorNote !== '' ? $errorNote : 'We could not send your request right now. Please call +91 94418 21998.',
    500,
    $sourcePage
);

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================
function clean_single_line($val, int $maxLen = 180): string
{
    $str = str_replace("\0", '', (string) $val);
    $str = preg_replace('/[\r\n\t]+/', ' ', $str) ?? '';
    $str = trim($str);
    return function_exists('mb_substr') ? mb_substr($str, 0, $maxLen, 'UTF-8') : substr($str, 0, $maxLen);
}

function clean_multiline($val, int $maxLen = 2500): string
{
    $str = str_replace("\0", '', (string) $val);
    $str = str_replace(["\r\n", "\r"], "\n", $str);
    $str = trim($str);
    return function_exists('mb_substr') ? mb_substr($str, 0, $maxLen, 'UTF-8') : substr($str, 0, $maxLen);
}

function get_client_ip(): string
{
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '0.0.0.0';
}

function check_rate_limit(string $ip, int $maxHits, int $windowSec): bool
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'primefprint_ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $ip) . '.json';
    $now = time();
    $hits = [];

    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $hits = array_values(array_filter($decoded, function ($ts) use ($now, $windowSec) {
                return is_int($ts) && ($now - $ts) < $windowSec;
            }));
        }
    }

    if (count($hits) >= $maxHits) {
        return false;
    }

    $hits[] = $now;
    @file_put_contents($file, json_encode($hits), LOCK_EX);
    return true;
}

function verify_google_recaptcha(string $token, string $secret, string $ip): array
{
    $verifyUrl = 'https://www.google.com/recaptcha/api/siteverify';
    $postFields = http_build_query([
        'secret'   => $secret,
        'response' => $token,
        'remoteip' => $ip,
    ]);

    $responseBody = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($verifyUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $responseBody = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $postFields,
                'timeout' => 10,
            ],
        ]);
        $responseBody = @file_get_contents($verifyUrl, false, $ctx);
    }

    if (!is_string($responseBody) || $responseBody === '') {
        return ['ok' => false, 'message' => 'Could not reach Google reCAPTCHA service. Please try again.'];
    }

    $data = json_decode($responseBody, true);
    if (!is_array($data) || empty($data['success'])) {
        return ['ok' => false, 'message' => 'reCAPTCHA verification failed. Please retry.'];
    }

    if (RECAPTCHA_MODE === 'v3' && isset($data['score']) && (float) $data['score'] < RECAPTCHA_V3_MIN_SCORE) {
        return ['ok' => false, 'message' => 'Security score check did not pass. Please call +91 94418 21998.'];
    }

    return ['ok' => true, 'message' => 'Verified'];
}

function send_via_native_mail(string $subject, string $htmlBody, string $replyToEmail, string $replyToName): bool
{
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $fromHeader = sprintf('"%s" <%s>', str_replace('"', '', MAIL_FROM_NAME), MAIL_FROM);

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $fromHeader,
        'X-Mailer: PHP/' . phpversion(),
    ];

    if ($replyToEmail !== '') {
        $safeReplyName = str_replace(['"', '<', '>'], '', $replyToName);
        $headers[] = sprintf('Reply-To: "%s" <%s>', $safeReplyName, $replyToEmail);
    } else {
        $headers[] = 'Reply-To: ' . MAIL_FROM;
    }

    if (MAIL_CC !== '') {
        $headers[] = 'Cc: ' . preg_replace('/[\r\n]+/', '', MAIL_CC);
    }

    $headerString = implode("\r\n", $headers);
    if (function_exists('escapeshellarg')) {
        $additionalParams = '-f ' . escapeshellarg(MAIL_FROM);
        if (@mail(MAIL_TO, $encodedSubject, $htmlBody, $headerString, $additionalParams)) {
            return true;
        }
    }

    return @mail(MAIL_TO, $encodedSubject, $htmlBody, $headerString);
}

function send_via_phpmailer(
    string $subject,
    string $htmlBody,
    string $plainBody,
    string $replyToEmail,
    string $replyToName
): array {
    if (file_exists(__DIR__ . '/vendor/autoload.php')) {
        require_once __DIR__ . '/vendor/autoload.php';
    } elseif (file_exists(__DIR__ . '/phpmailer/src/PHPMailer.php')) {
        require_once __DIR__ . '/phpmailer/src/Exception.php';
        require_once __DIR__ . '/phpmailer/src/PHPMailer.php';
        require_once __DIR__ . '/phpmailer/src/SMTP.php';
    } else {
        return ['ok' => false, 'error' => 'USE_SMTP is true, but PHPMailer library was not found in /vendor or /phpmailer.'];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = SMTP_SECURE;
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $mail->addAddress(MAIL_TO);

        if ($replyToEmail !== '') {
            $mail->addReplyTo($replyToEmail, $replyToName);
        }
        if (MAIL_CC !== '') {
            foreach (array_map('trim', explode(',', MAIL_CC)) as $cc) {
                if (filter_var($cc, FILTER_VALIDATE_EMAIL)) {
                    $mail->addCC($cc);
                }
            }
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $plainBody;

        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'Unable to send email at the moment. Please call +91 94418 21998.'];
    }
}

function format_service_label(string $code): string
{
    switch ($code) {
        case 'pcc':       return 'Police Clearance Certificate (PCC)';
        case 'finra':     return 'FINRA Corporate Fingerprinting';
        case 'licensing': return 'FBI FD-258 / Medical / Gaming Licensing';
        case 'doorstep':  return 'Doorstep Fingerprinting Service (Across the Country)';
        default:          return $code;
    }
}

function format_purpose_label(string $code): string
{
    switch ($code) {
        case 'immigration': return 'Immigration / Permanent Residency (PR)';
        case 'employment':  return 'Employment Abroad / Work Permit';
        case 'student':     return 'Student Visa / University Admission';
        case 'nursing':     return 'Medical / Nursing License (NCLEX/CGFNS)';
        case 'citizenship': return 'Citizenship / Naturalization';
        default:            return $code;
    }
}

function format_batch_label(string $code): string
{
    switch ($code) {
        case 'individual':  return 'Individual Appointment (1 Applicant)';
        case 'batch_small': return 'Small Corporate Batch (2 - 5 Applicants)';
        case 'batch_large': return 'Large Corporate Batch (5+ On-site)';
        default:            return $code;
    }
}
