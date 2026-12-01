<?php
declare(strict_types=1);

define('MUTQIN_APP_URL', rtrim((string)(getenv('MUTQIN_APP_URL') ?: 'http://localhost/projek_mapel'), '/'));

function mutqinWriteSmtpSettings(array $settings): void
{
    unset($settings['password']);
    $encoded = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false || file_put_contents(__DIR__ . '/storage/email_settings.json', $encoded, LOCK_EX) === false) {
        throw new RuntimeException('Pengaturan email belum dapat disimpan di folder storage.');
    }
}

function mutqinSmtpSettings(): array
{
    $environmentPassword = preg_replace('/\s+/', '', (string)(getenv('MUTQIN_SMTP_PASSWORD') ?: '')) ?? '';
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
            if ($key !== 'password' && isset($stored[$key]) && is_scalar($stored[$key])) $settings[$key] = (string)$stored[$key];
        }
        if (array_key_exists('password', $stored) && $environmentPassword !== '') mutqinWriteSmtpSettings($settings);
    } else {
        $settings['host'] = trim((string)(getenv('MUTQIN_SMTP_HOST') ?: $settings['host']));
        $settings['port'] = (string)(getenv('MUTQIN_SMTP_PORT') ?: $settings['port']);
        $settings['security'] = strtolower(trim((string)(getenv('MUTQIN_SMTP_SECURITY') ?: $settings['security'])));
        $settings['username'] = trim((string)(getenv('MUTQIN_SMTP_USER') ?: ''));
        $settings['fromEmail'] = strtolower(trim((string)(getenv('MUTQIN_SMTP_FROM_EMAIL') ?: $settings['username'])));
        $settings['fromName'] = trim((string)(getenv('MUTQIN_SMTP_FROM_NAME') ?: $settings['fromName']));
    }

    $settings['password'] = $environmentPassword;
    return $settings;
}

function mutqinSmtpValidationError(array $settings): ?string
{
    $host = trim((string)($settings['host'] ?? ''));
    $port = filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]]);
    $security = strtolower(trim((string)($settings['security'] ?? '')));
    $username = trim((string)($settings['username'] ?? ''));
    $fromEmail = trim((string)($settings['fromEmail'] ?? ''));

    if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) return 'Nama host SMTP tidak valid.';
    if ($port === false) return 'Port SMTP tidak valid.';
    if (!in_array($security, ['starttls', 'ssl'], true)) return 'Jenis keamanan SMTP tidak valid.';
    if (!filter_var($username, FILTER_VALIDATE_EMAIL)) return 'Alamat Gmail SMTP tidak valid.';
    if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) return 'Alamat pengirim email tidak valid.';
    if (trim((string)($settings['password'] ?? '')) === '') return 'Atur MUTQIN_SMTP_PASSWORD di environment Apache, lalu restart Apache.';
    if (trim((string)($settings['fromName'] ?? '')) === '') return 'Nama pengirim email wajib diisi.';

    $appUrl = trim(MUTQIN_APP_URL);
    $urlParts = parse_url($appUrl);
    if (filter_var($appUrl, FILTER_VALIDATE_URL) === false
        || !is_array($urlParts)
        || !in_array(strtolower((string)($urlParts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($urlParts['host'])
        || count(array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($urlParts))) > 0) {
        return 'MUTQIN_APP_URL harus berupa URL aplikasi HTTP atau HTTPS yang valid.';
    }
    return null;
}

function mutqinSmtpIsConfigured(array $settings): bool
{
    return mutqinSmtpValidationError($settings) === null;
}

function mutqinSaveSmtpSettings(string $email): void
{
    $email = strtolower(trim($email));
    $settings = [
        'host'=>'smtp.gmail.com',
        'port'=>'587',
        'security'=>'starttls',
        'username'=>$email,
        'password'=>preg_replace('/\s+/', '', (string)(getenv('MUTQIN_SMTP_PASSWORD') ?: '')) ?? '',
        'fromEmail'=>$email,
        'fromName'=>'MutqinSpace',
    ];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) throw new InvalidArgumentException('Masukkan alamat Gmail yang valid.');
    $validationError = mutqinSmtpValidationError($settings);
    if ($validationError !== null) throw new InvalidArgumentException($validationError);
    mutqinWriteSmtpSettings($settings);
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

function mutqinEncodeHeaderText(string $value): string
{
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === false) throw new RuntimeException('Teks header email bukan UTF-8 yang valid.');

    $chunks = [];
    $chunk = '';
    foreach ($characters as $character) {
        if ($chunk !== '' && strlen($chunk) + strlen($character) > 45) {
            $chunks[] = $chunk;
            $chunk = '';
        }
        $chunk .= $character;
    }
    if ($chunk !== '') $chunks[] = $chunk;

    return implode("\r\n ", array_map(
        static fn(string $part): string => '=?UTF-8?B?' . base64_encode($part) . '?=',
        $chunks
    ));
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

function mutqinInformationNotificationCopy(array $information, string $className, string $teacherName): array
{
    $title = (string)($information['title'] ?? 'Informasi kelas');
    $category = trim((string)($information['category'] ?? ''));
    $bodyText = (string)($information['body'] ?? '');
    $classLabel = $className === 'semua kelas' ? 'semua kelas' : 'kelas ' . $className;
    $appUrl = rtrim(MUTQIN_APP_URL, '/') . '/index.php';
    $details = ['Judul: ' . $title];
    if ($category !== '') $details[] = 'Kategori: ' . $category;
    $body = implode("\r\n", array_merge([
        'Halo, siswa dari ' . $classLabel . '!',
        '',
        'Ada informasi baru dari guru kelasmu di MutqinSpace.',
        '',
    ], $details, [
        '',
        $bodyText,
        '',
        'Dibagikan oleh: ' . $teacherName,
        'Buka MutqinSpace untuk membaca informasi kelas.',
        $appUrl,
    ]));
    $categoryRow = $category !== '' ? '<br><strong>Kategori:</strong> ' . mutqinEmailEscape($category) : '';
    $html = '<!doctype html><html lang="id"><body style="margin:0;padding:24px;background:#f3f7f3;font-family:Arial,Helvetica,sans-serif;color:#23352a;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e1e9e2;border-radius:12px;">'
        . '<tr><td style="padding:28px;">'
        . '<p style="margin:0 0 8px;color:#287447;font-size:13px;font-weight:bold;letter-spacing:1px;">MUTQINSPACE</p>'
        . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.35;color:#203b2a;">Informasi baru untuk ' . mutqinEmailEscape($classLabel) . '</h1>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.6;">Guru kelasmu membagikan informasi baru.</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;background:#f7faf7;border-radius:8px;">'
        . '<tr><td style="padding:16px;font-size:14px;line-height:1.8;">'
        . '<strong>Judul:</strong> ' . mutqinEmailEscape($title) . $categoryRow
        . '</td></tr></table>'
        . '<div style="margin:22px 0;font-size:14px;line-height:1.7;">' . nl2br(mutqinEmailEscape($bodyText), false) . '</div>'
        . '<p style="margin:0 0 10px;color:#526357;font-size:13px;line-height:1.6;">Dibagikan oleh: ' . mutqinEmailEscape($teacherName) . '</p>'
        . '<p style="margin:0 0 20px;"><a href="' . mutqinEmailEscape($appUrl) . '" style="display:inline-block;padding:13px 20px;border-radius:8px;background:#287447;color:#ffffff;text-decoration:none;font-size:14px;font-weight:bold;">Buka MutqinSpace</a></p>'
        . '</td></tr></table></body></html>';

    return ['subject'=>'Informasi baru untuk ' . $classLabel . ': ' . $title,'body'=>$body,'html'=>$html];
}

function mutqinSendNotification(array $recipients, array $copy): array
{
    $settings = mutqinSmtpSettings();
    $host = trim((string)$settings['host']);
    $security = strtolower(trim((string)$settings['security']));
    $username = trim((string)$settings['username']);
    $password = (string)$settings['password'];
    $fromEmail = strtolower(trim((string)($settings['fromEmail'] ?: $username)));
    $fromName = trim((string)$settings['fromName']);
    $port = filter_var($settings['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]]);

    $validationError = mutqinSmtpValidationError($settings);
    if ($validationError !== null) throw new RuntimeException($validationError);

    $validRecipients = [];
    $failedCount = 0;
    foreach ($recipients as $recipient) {
        $email = strtolower(trim((string)$recipient));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $validRecipients[$email] = true;
        else $failedCount++;
    }
    if (!$validRecipients) return ['sent'=>0, 'failed'=>$failedCount];

    $boundary = 'mutqinspace_' . bin2hex(random_bytes(12));
    $safeFromName = str_replace(["\r", "\n"], ' ', $fromName);
    $encodedFromName = mutqinEncodeHeaderText($safeFromName);
    $encodedSubject = mutqinEncodeHeaderText($copy['subject']);
    $messageBody = implode("\r\n", [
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
        $sentCount = 0;
        foreach (array_keys($validRecipients) as $recipient) {
            try {
                mutqinSmtpCommand($socket, 'MAIL FROM:<' . $fromEmail . '>', ['250']);
                mutqinSmtpCommand($socket, 'RCPT TO:<' . $recipient . '>', ['250', '251']);
                mutqinSmtpCommand($socket, 'DATA', ['354']);
                $headers = implode("\r\n", [
                    'To: <' . $recipient . '>',
                    'From: ' . $encodedFromName . ' <' . $fromEmail . '>',
                    'Subject: ' . $encodedSubject,
                    'Date: ' . date(DATE_RFC2822),
                    'MIME-Version: 1.0',
                    'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
                    '',
                    $messageBody,
                ]);
                $headers = preg_replace('/(?m)^\./', '..', $headers) ?? $headers;
                mutqinSmtpWrite($socket, $headers . ".\r\n");
                mutqinSmtpReadResponse($socket, ['250']);
                $sentCount++;
            } catch (RuntimeException $exception) {
                $failedCount++;
                error_log('MutqinSpace email delivery failed for one recipient: ' . $exception->getMessage());
                mutqinSmtpCommand($socket, 'RSET', ['250']);
            }
        }
        mutqinSmtpWrite($socket, "QUIT\r\n");
        return ['sent'=>$sentCount, 'failed'=>$failedCount];
    } finally {
        fclose($socket);
    }
}

function mutqinSendTaskNotification(array $recipients, array $assignment, string $className, string $teacherName): array
{
    $due = (string)($assignment['due'] ?? '');
    $dueDate = DateTime::createFromFormat('!Y-m-d\TH:i', $due, new DateTimeZone('Asia/Jakarta'));
    if ($dueDate) $due = $dueDate->format('d M Y, H:i') . ' WIB';
    $copy = mutqinTaskNotificationCopy($assignment, $className, $teacherName, $due, random_int(0, 5));
    return mutqinSendNotification($recipients, $copy);
}

function mutqinSendInformationNotification(array $recipients, array $information, string $className, string $teacherName): array
{
    return mutqinSendNotification(
        $recipients,
        mutqinInformationNotificationCopy($information, $className, $teacherName)
    );
}
