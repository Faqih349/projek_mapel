<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/db.php';

$readInput = static function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    $value = fgets(STDIN);
    return trim($value === false ? '' : $value);
};

try {
    $db = mutqinDb();
    if ((int)$db->query("SELECT COUNT(*) FROM users WHERE role='teacher'")->fetchColumn() > 0) {
        fwrite(STDERR, "Akun guru sudah tersedia; pembuatan akun awal dibatalkan.\n");
        exit(1);
    }

    $name = $readInput('Nama guru: ');
    $username = strtolower($readInput('Nama pengguna (3-60 karakter): '));
    $email = strtolower($readInput('Email: '));
    $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($name === '' || $nameLength > 150) {
        throw new InvalidArgumentException('Nama wajib diisi dan maksimal 150 karakter.');
    }
    if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/D', $username)) {
        throw new InvalidArgumentException('Nama pengguna hanya boleh berisi huruf, angka, titik, garis bawah, dan tanda hubung.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        throw new InvalidArgumentException('Alamat email tidak valid.');
    }

    $parts = preg_split('/\s+/', $name) ?: [$name];
    $initialParts = array_slice($parts, 0, 2);
    $initials = '';
    foreach ($initialParts as $part) {
        $initials .= function_exists('mb_substr') ? mb_substr($part, 0, 1, 'UTF-8') : substr($part, 0, 1);
    }
    $initials = function_exists('mb_strtoupper') ? mb_strtoupper($initials, 'UTF-8') : strtoupper($initials);
    $password = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $statement = $db->prepare('INSERT INTO users (username,name,email,initials,class_name,nisn,role,password_hash) VALUES (:username,:name,:email,:initials,:class_name,:nisn,:role,:password_hash)');
    $statement->execute([
        'username'=>$username,
        'name'=>$name,
        'email'=>$email,
        'initials'=>$initials,
        'class_name'=>'',
        'nisn'=>'',
        'role'=>'teacher',
        'password_hash'=>password_hash($password, PASSWORD_DEFAULT),
    ]);

    fwrite(STDOUT, "Akun guru awal berhasil dibuat.\nNama pengguna: {$username}\nKata sandi awal (tampilkan sekali): {$password}\nGanti kata sandi setelah login pertama.\n");
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} catch (PDOException $exception) {
    if (($exception->errorInfo[0] ?? null) === '23000') {
        fwrite(STDERR, "Nama pengguna atau email sudah digunakan.\n");
        exit(1);
    }
    error_log('MutqinSpace initial teacher setup failed: ' . $exception->getMessage());
    fwrite(STDERR, "Akun guru awal belum dapat dibuat. Periksa database.\n");
    exit(1);
} catch (Throwable $exception) {
    error_log('MutqinSpace initial teacher setup failed: ' . $exception->getMessage());
    fwrite(STDERR, "Akun guru awal belum dapat dibuat.\n");
    exit(1);
}
