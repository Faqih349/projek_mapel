<?php
declare(strict_types=1);

define('MUTQIN_APP_URL', 'http://localhost/projek_mapel');

function mutqinSmtpSettings(): array
{
    $settings = [
        'host'=>'smtp.gmail.com',
        'port'=>'587',
        'security'=>'starttls',
        'username'=>'',
        'password'=>'',
        'fromEmail'=>'',
        'fromName'=>'MutqinSpace',
    ];
    $settingsPath = __DIR__ . '/storage/email_settings.json';

    if (is_file($settingsPath)) {
        $contents = file_get_contents($settingsPath);
        $stored = $contents === false ? null : json_decode($contents, true);
        if (!is_array($stored)) throw new RuntimeException('Pengaturan email tersimpan tidak dapat dibaca.');
        foreach (array_keys($settings) as $key) {
            if (isset($stored[$key]) && is_scalar($stored[$key])) $settings[$key] = (string)$stored[$key];
        }
    } else {
        $settings['host'] = trim((string)(getenv('MUTQIN_SMTP_HOST') ?: $settings['host']));
        $settings['port'] = (string)(getenv('MUTQIN_SMTP_PORT') ?: $settings['port']);
        $settings['security'] = strtolower(trim((string)(getenv('MUTQIN_SMTP_SECURITY') ?: $settings['security'])));
        $settings['username'] = trim((string)(getenv('MUTQIN_SMTP_USER') ?: ''));
        $settings['password'] = preg_replace('/\s+/', '', (string)(getenv('MUTQIN_SMTP_PASSWORD') ?: '')) ?? '';
        $settings['fromEmail'] = strtolower(trim((string)(getenv('MUTQIN_SMTP_FROM_EMAIL') ?: $settings['username'])));
        $settings['fromName'] = trim((string)(getenv('MUTQIN_SMTP_FROM_NAME') ?: $settings['fromName']));
    }

    $settings['password'] = preg_replace('/\s+/', '', (string)$settings['password']) ?? '';
    return $settings;
}

function mutqinSmtpIsConfigured(): bool
{
    $settings = mutqinSmtpSettings();
    return trim((string)$settings['username']) !== ''
        && trim((string)$settings['password']) !== ''
        && filter_var((string)$settings['username'], FILTER_VALIDATE_EMAIL) !== false;
}

function mutqinSaveSmtpSettings(string $email, string $appPassword): void
{
    $currentSettings = mutqinSmtpSettings();
    $appPassword = preg_replace('/\s+/', '', $appPassword) ?? '';
    if ($appPassword === '') $appPassword = (string)$currentSettings['password'];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $appPassword === '') {
        throw new InvalidArgumentException('Alamat Gmail dan App Password wajib diisi.');
    }

    $settings = [
        'host'=>'smtp.gmail.com',
        'port'=>'587',
        'security'=>'starttls',
        'username'=>$email,
        'password'=>$appPassword,
        'fromEmail'=>$email,
        'fromName'=>'MutqinSpace',
    ];
    $encoded = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false || file_put_contents(__DIR__ . '/storage/email_settings.json', $encoded, LOCK_EX) === false) {
        throw new RuntimeException('Pengaturan Gmail belum dapat disimpan di folder storage.');
    }
}

function mutqinSmtpWrite($socket, string $data): void
{
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
        $written = fwrite($socket, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Tidak dapat mengirim data ke server email.');
        }
        $offset += $written;
    }
}

function mutqinSmtpReadResponse($socket, array $expectedCodes): string
{
    do {
        $line = fgets($socket, 515);
        if ($line === false || !preg_match('/^(\d{3})([ -])/', $line, $matches)) {
            throw new RuntimeException('Respons server email tidak valid.');
        }
        $code = $matches[1];
        $hasMoreLines = $matches[2] === '-';
    } while ($hasMoreLines);

    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('Server email menolak permintaan (kode ' . $code . ').');
    }
    return $code;
}

function mutqinSmtpCommand($socket, string $command, array $expectedCodes): string
{
    mutqinSmtpWrite($socket, $command . "\r\n");
    return mutqinSmtpReadResponse($socket, $expectedCodes);
}

function mutqinEmailEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mutqinTaskNotificationCopy(array $assignment, string $className, string $teacherName, string $due, int $variant): array
{
    $title = (string)($assignment['title'] ?? 'Kegiatan belajar');
    $type = match ($assignment['type'] ?? '') {
        'quiz' => 'kuis',
        'essay_quiz' => 'kuis campuran',
        default => 'tugas',
    };
    $description = (string)($assignment['description'] ?? 'Belum ada deskripsi tambahan.');
    $taskId = (string)($assignment['id'] ?? '');
    $appUrl = rtrim(MUTQIN_APP_URL, '/') . '/index.php';
    if ($taskId !== '' && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $taskId)) {
        $appUrl .= '?task=' . rawurlencode($taskId);
    }
    $intros = [
        'Ada kegiatan belajar baru yang sudah disiapkan untukmu. Yuk, cek detailnya:',
        'Siap menambah pengalaman belajar? Ada kegiatan baru yang menunggumu:',
        'Jangan sampai terlewat—kegiatan belajar baru ini sudah tersedia:',
        'Kesempatan belajar baru sudah hadir. Simak detail kegiatannya:',
        'Yuk, lanjutkan perjalanan belajarmu dengan kegiatan berikut:',
        'Ada hal baru untuk dipelajari di kelasmu. Lihat informasinya:',
    ];
    $outros = [
        'Masuk ke MutqinSpace untuk membaca petunjuk lengkap dan mulai mengerjakannya.',
        'Kalau sudah siap, buka MutqinSpace dan lanjutkan kegiatan belajarmu.',
        'Simpan informasi tenggatnya, lalu kunjungi MutqinSpace untuk melihat petunjuk.',
        'Klik tombol di bawah untuk membuka MutqinSpace dan melihat tugasnya.',
        'Buka kegiatan ini di MutqinSpace saat kamu siap untuk belajar.',
        'Jangan lupa periksa petunjuk lengkapnya di MutqinSpace.',
    ];
    $subjects = [
        'Kegiatan baru menanti: ' . $title,
        'Yuk, mulai ' . $type . ': ' . $title,
        ucfirst($type) . ' baru untuk kelas ' . $className . ': ' . $title,
        'Saatnya belajar: ' . $title,
        'Pengingat kegiatan belajar: ' . $title,
        'Informasi ' . $type . ': ' . $title,
    ];
    $variant = (($variant % count($subjects)) + count($subjects)) % count($subjects);
    $body = implode("\r\n", [
        'Halo, teman belajar!',
        '',
        $intros[$variant],
        '',
        'Judul: ' . $title,
        'Jenis kegiatan: ' . ucfirst($type),
        'Kelas: ' . $className,
        'Tenggat: ' . ($due !== '' ? $due : 'Belum ditentukan'),
        '',
        'Tentang kegiatan ini:',
        $description,
        '',
        $outros[$variant],
        'Dibuat oleh: ' . $teacherName,
        '',
        'Semangat belajar,',
        'Tim MutqinSpace',
        '',
        'Buka kegiatan: ' . $appUrl,
    ]);
    $htmlBody = '<!doctype html><html lang="id"><body style="margin:0;padding:24px;background:#f3f7f3;font-family:Arial,Helvetica,sans-serif;color:#23352a;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e1e9e2;border-radius:12px;">'
        . '<tr><td style="padding:28px;">'
        . '<p style="margin:0 0 8px;color:#287447;font-size:13px;font-weight:bold;letter-spacing:1px;">MUTQINSPACE</p>'
        . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.35;color:#203b2a;">Ada kegiatan belajar baru</h1>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.6;">Halo, teman belajar! ' . mutqinEmailEscape($intros[$variant]) . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;background:#f7faf7;border-radius:8px;">'
        . '<tr><td style="padding:16px;font-size:14px;line-height:1.8;">'
        . '<strong>Judul:</strong> ' . mutqinEmailEscape($title) . '<br>'
        . '<strong>Jenis kegiatan:</strong> ' . mutqinEmailEscape(ucfirst($type)) . '<br>'
        . '<strong>Kelas:</strong> ' . mutqinEmailEscape($className) . '<br>'
        . '<strong>Tenggat:</strong> ' . mutqinEmailEscape($due !== '' ? $due : 'Belum ditentukan')
        . '</td></tr></table>'
        . '<h2 style="margin:22px 0 8px;font-size:16px;color:#203b2a;">Tentang kegiatan ini</h2>'
        . '<p style="margin:0;font-size:14px;line-height:1.7;">' . nl2br(mutqinEmailEscape($description), false) . '</p>'
        . '<p style="margin:20px 0;font-size:14px;line-height:1.6;">' . mutqinEmailEscape($outros[$variant]) . '</p>'
        . '<p style="margin:0 0 20px;"><a href="' . mutqinEmailEscape($appUrl) . '" style="display:inline-block;padding:13px 20px;border-radius:8px;background:#287447;color:#ffffff;text-decoration:none;font-size:14px;font-weight:bold;">Buka kegiatan di MutqinSpace</a></p>'
        . '<p style="margin:0;color:#526357;font-size:13px;line-height:1.6;">Dibuat oleh: ' . mutqinEmailEscape($teacherName) . '<br>Semangat belajar,<br>Tim MutqinSpace</p>'
        . '</td></tr></table></body></html>';

    return ['subject'=>$subjects[$variant], 'body'=>$body, 'html'=>$htmlBody];
}

function mutqinSendTaskNotification(array $recipients, array $assignment, string $className, string $teacherName): int
{
    $settings = mutqinSmtpSettings();
    $host = trim((string)$settings['host']);
    $security = strtolower(trim((string)$settings['security']));
    $username = trim((string)$settings['username']);
    $password = (string)$settings['password'];
    $fromEmail = strtolower(trim((string)($settings['fromEmail'] ?: $username)));
    $fromName = trim((string)$settings['fromName']);
    $port = filter_var($settings['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]]);

    if ($host === '' || $port === false || !in_array($security, ['starttls', 'ssl'], true)
        || !filter_var($username, FILTER_VALIDATE_EMAIL) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
        || $password === '' || $fromName === '') {
        throw new RuntimeException('Konfigurasi SMTP belum lengkap atau tidak valid.');
    }
    if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
        throw new RuntimeException('Nama host SMTP tidak valid.');
    }
    if ($username !== '' && (str_contains($username, "\r") || str_contains($username, "\n"))) {
        throw new RuntimeException('Nama pengguna SMTP tidak valid.');
    }

    $validRecipients = [];
    foreach ($recipients as $recipient) {
        $email = strtolower(trim((string)$recipient));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $validRecipients[$email] = true;
    }
    if (!$validRecipients) return 0;

    $due = (string)($assignment['due'] ?? '');
    $dueDate = DateTime::createFromFormat('!Y-m-d\TH:i', $due, new DateTimeZone('Asia/Jakarta'));
    if ($dueDate) $due = $dueDate->format('d M Y, H:i') . ' WIB';
    $copy = mutqinTaskNotificationCopy($assignment, $className, $teacherName, $due, random_int(0, 5));
    $boundary = 'mutqinspace_' . bin2hex(random_bytes(12));

    $socketHost = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create(['ssl'=>[
        'verify_peer'=>true,
        'verify_peer_name'=>true,
        'peer_name'=>$host,
    ]]);
    $socket = @stream_socket_client($socketHost, $errorCode, $errorMessage, 10, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        throw new RuntimeException('Tidak dapat terhubung ke server email (kode ' . $errorCode . ').');
    }

    stream_set_timeout($socket, 10);
    try {
        mutqinSmtpReadResponse($socket, ['220']);
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '-', gethostname() ?: 'localhost');
        mutqinSmtpCommand($socket, 'EHLO ' . ($helo ?: 'localhost'), ['250']);

        if ($security === 'starttls') {
            mutqinSmtpCommand($socket, 'STARTTLS', ['220']);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('Koneksi TLS ke server email gagal.');
            }
            mutqinSmtpCommand($socket, 'EHLO ' . ($helo ?: 'localhost'), ['250']);
        }

        mutqinSmtpCommand($socket, 'AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password), ['235']);
        mutqinSmtpCommand($socket, 'MAIL FROM:<' . $fromEmail . '>', ['250']);
        foreach (array_keys($validRecipients) as $recipient) {
            mutqinSmtpCommand($socket, 'RCPT TO:<' . $recipient . '>', ['250', '251']);
        }
        mutqinSmtpCommand($socket, 'DATA', ['354']);

        $safeFromName = str_replace(["\r", "\n"], ' ', $fromName);
        $encodedFromName = '=?UTF-8?B?' . base64_encode($safeFromName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($copy['subject']) . '?=';
        $headers = implode("\r\n", [
            'To: undisclosed-recipients:;',
            'From: ' . $encodedFromName . ' <' . $fromEmail . '>',
            'Subject: ' . $encodedSubject,
            'Date: ' . date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            '',
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($copy['body']), 76, "\r\n"),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($copy['html']), 76, "\r\n"),
            '--' . $boundary . '--',
            '',
        ]);
        $headers = preg_replace('/(?m)^\./', '..', $headers) ?? $headers;
        mutqinSmtpWrite($socket, $headers . ".\r\n");
        mutqinSmtpReadResponse($socket, ['250']);
        mutqinSmtpWrite($socket, "QUIT\r\n");
        return count($validRecipients);
    } finally {
        fclose($socket);
    }
}
