<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
    exit;
}

function json_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function clean_header_value(string $value): string
{
    return trim(str_replace(["\r", "\n"], ' ', $value));
}

function format_address(string $email, string $name = ''): string
{
    $safeEmail = filter_var($email, FILTER_SANITIZE_EMAIL) ?: '';
    if ($safeEmail === '') {
        return '';
    }

    $safeName = clean_header_value($name);
    if ($safeName === '') {
        return '<' . $safeEmail . '>';
    }

    $encodedName = '=?UTF-8?B?' . base64_encode($safeName) . '?=';
    return $encodedName . ' <' . $safeEmail . '>';
}

function smtp_read($socket): array
{
    $response = '';
    while (!feof($socket)) {
        $line = fgets($socket, 515);
        if ($line === false) {
            break;
        }
        $response .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }

    if ($response === '') {
        throw new RuntimeException('No response from SMTP server.');
    }

    $code = (int) substr($response, 0, 3);
    return [$code, $response];
}

function smtp_expect($socket, array $expectedCodes): string
{
    [$code, $response] = smtp_read($socket);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('SMTP error (' . $code . '): ' . trim($response));
    }

    return $response;
}

function smtp_command($socket, string $command, array $expectedCodes): string
{
    fwrite($socket, $command . "\r\n");
    return smtp_expect($socket, $expectedCodes);
}

function smtp_send_mail(array $config, string $toEmail, string $subject, string $body, string $replyToEmail = '', string $replyToName = ''): void
{
    $lastError = 'Unable to connect to SMTP server.';
    $connectTimeout = isset($config['connect_timeout']) ? (int) $config['connect_timeout'] : 8;
    $readTimeout = isset($config['read_timeout']) ? (int) $config['read_timeout'] : 8;

    foreach ($config['hosts'] as $host) {
        $socket = null;
        try {
            $socket = stream_socket_client(
                'tcp://' . $host . ':' . $config['port'],
                $errno,
                $errstr,
                $connectTimeout,
                STREAM_CLIENT_CONNECT
            );

            if (!$socket) {
                throw new RuntimeException('Connection failed: ' . $errstr . ' (' . $errno . ')');
            }

            stream_set_timeout($socket, $readTimeout);
            smtp_expect($socket, [220]);
            smtp_command($socket, 'EHLO ' . $config['ehlo_domain'], [250]);

            smtp_command($socket, 'STARTTLS', [220]);
            $tlsEnabled = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($tlsEnabled !== true) {
                throw new RuntimeException('Unable to establish TLS connection.');
            }

            smtp_command($socket, 'EHLO ' . $config['ehlo_domain'], [250]);
            smtp_command($socket, 'AUTH LOGIN', [334]);
            smtp_command($socket, base64_encode($config['username']), [334]);
            smtp_command($socket, base64_encode(str_replace(' ', '', $config['password'])), [235]);

            smtp_command($socket, 'MAIL FROM:<' . $config['from_email'] . '>', [250]);
            smtp_command($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
            smtp_command($socket, 'DATA', [354]);

            $headers = [
                'From: ' . format_address($config['from_email'], $config['from_name']),
                'To: ' . format_address($toEmail),
                'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit'
            ];

            if ($replyToEmail !== '') {
                $headers[] = 'Reply-To: ' . format_address($replyToEmail, $replyToName);
            }

            $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
            $message = preg_replace('/(?m)^\./', '..', $message);

            fwrite($socket, $message . "\r\n.\r\n");
            smtp_expect($socket, [250]);
            smtp_command($socket, 'QUIT', [221]);
            fclose($socket);
            return;
        } catch (Throwable $e) {
            $lastError = $e->getMessage();
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    throw new RuntimeException($lastError);
}

function append_lead_to_csv(array $lead): void
{
    $storageDir = __DIR__ . '/storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true) && !is_dir($storageDir)) {
        return;
    }

    $csvPath = $storageDir . '/leads.csv';
    $isNew = !file_exists($csvPath);

    $fp = @fopen($csvPath, 'ab');
    if (!$fp) {
        return;
    }

    if (flock($fp, LOCK_EX)) {
        if ($isNew) {
            fputcsv($fp, ['submitted_at', 'full_name', 'email', 'phone', 'salary_value', 'salary_label']);
        }

        fputcsv($fp, [
            $lead['submitted_at'],
            $lead['full_name'],
            $lead['email'],
            $lead['phone'],
            $lead['salary_value'],
            $lead['salary_label']
        ]);
        flock($fp, LOCK_UN);
    }

    fclose($fp);
}

$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$fullName = trim((string) ($input['fullName'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$phone = preg_replace('/[\s\-\(\)]+/', '', (string) ($input['phone'] ?? ''));
$salaryValue = trim((string) ($input['salary'] ?? ''));
$salaryLabel = trim((string) ($input['salaryLabel'] ?? $salaryValue));

$allowedSalaryValues = ['<3000', '3000-5000', '5000-10000', '10000+'];

if (mb_strlen($fullName) < 3) {
    json_response(422, ['success' => false, 'message' => 'Full name must be at least 3 characters.']);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(422, ['success' => false, 'message' => 'Please enter a valid email address.']);
}

if (!preg_match('/^\+9715\d{8}$/', $phone)) {
    json_response(422, ['success' => false, 'message' => 'Please enter a valid UAE phone number.']);
}

if (!in_array($salaryValue, $allowedSalaryValues, true)) {
    json_response(422, ['success' => false, 'message' => 'Please select a valid salary range.']);
}

$smtpConfig = [
    // Use Gmail SMTP directly to avoid fallback timeout delays.
    'hosts' => ['smtp.gmail.com'],
    'port' => 587,
    'connect_timeout' => 8,
    'read_timeout' => 8,
    'ehlo_domain' => ($_SERVER['HTTP_HOST'] ?? 'localhost'),
    'username' => 'devacommon123@gmail.com',
    'password' => 'bcmf ftcx omyt wgst',
    'from_email' => 'devacommon123@gmail.com',
    'from_name' => 'UAE Car Loan Assistance'
];

$adminEmail = 'uaeautoloans@gmail.com';
$submittedAt = gmdate('Y-m-d H:i:s') . ' UTC';

$lead = [
    'submitted_at' => $submittedAt,
    'full_name' => $fullName,
    'email' => $email,
    'phone' => $phone,
    'salary_value' => $salaryValue,
    'salary_label' => $salaryLabel
];

$adminSubject = 'New Car Loan Lead - ' . $fullName;
$adminBody = "New lead received from UAE Car Loan Assistance website.\n\n"
    . "Submitted At: {$submittedAt}\n"
    . "Full Name: {$fullName}\n"
    . "Email: {$email}\n"
    . "Phone: {$phone}\n"
    . "Monthly Salary: {$salaryLabel} ({$salaryValue})\n";

$customerSubject = 'We Received Your Car Loan Request';
$customerBody = "Hi {$fullName},\n\n"
    . "Thank you for contacting UAE Car Loan Assistance.\n"
    . "We have received your request and our team will contact you shortly.\n\n"
    . "Your submitted details:\n"
    . "- Full Name: {$fullName}\n"
    . "- Email: {$email}\n"
    . "- Phone: {$phone}\n"
    . "- Monthly Salary: {$salaryLabel}\n\n"
    . "For urgent support, call +971 528664898.\n\n"
    . "Regards,\n"
    . "UAE Car Loan Assistance";

try {
    smtp_send_mail($smtpConfig, $adminEmail, $adminSubject, $adminBody, $email, $fullName);
    smtp_send_mail($smtpConfig, $email, $customerSubject, $customerBody);
    append_lead_to_csv($lead);

    json_response(200, [
        'success' => true,
        'message' => 'Request submitted successfully.'
    ]);
} catch (Throwable $e) {
    json_response(500, [
        'success' => false,
        'message' => 'Submission failed. Please try again in a moment.'
    ]);
}
