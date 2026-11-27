<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function teacherAccountCreateReply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    teacherAccountCreateReply(405, ['ok'=>false,'message'=>'Metode permintaan tidak didukung.']);
}
if (empty($_SESSION['user'])) {
    teacherAccountCreateReply(401, ['ok'=>false,'message'=>'Silakan masuk kembali.']);
}
if (($_SESSION['user']['role'] ?? '') !== 'teacher') {
    teacherAccountCreateReply(403, ['ok'=>false,'message'=>'Hanya akun guru yang dapat membuat akun guru lain.']);
}

$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($payload['csrfToken'] ?? ''))) {
    teacherAccountCreateReply(403, ['ok'=>false,'message'=>'Sesi berakhir. Muat ulang halaman lalu coba lagi.']);
}

$name = trim((string)($payload['name'] ?? ''));
$username = strtolower(trim((string)($payload['username'] ?? '')));
$email = strtolower(trim((string)($payload['email'] ?? '')));
$password = (string)($payload['password'] ?? '');
$confirmPassword = (string)($payload['confirmPassword'] ?? '');
$nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);

if ($name === '' || $nameLength > 150) {
    teacherAccountCreateReply(422, ['ok'=>false,'message'=>'Nama lengkap wajib diisi dan maksimal 150 karakter.']);
}
if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/D', $username)) {
    teacherAccountCreateReply(422, ['ok'=>false,'message'=>'Nama pengguna harus 3–60 karakter dan hanya boleh memakai huruf, angka, titik, garis bawah, atau tanda hubung.']);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    teacherAccountCreateReply(422, ['ok'=>false,'message'=>'Masukkan alamat email yang valid.']);
}
if (strlen($password) < 8 || strlen($password) > 1024) {
    teacherAccountCreateReply(422, ['ok'=>false,'message'=>'Kata sandi harus terdiri dari 8–1024 karakter.']);
}
if ($password !== $confirmPassword) {
    teacherAccountCreateReply(422, ['ok'=>false,'message'=>'Konfirmasi kata sandi tidak sama.']);
}

try {
    $db = mutqinDb();
    $creator = $db->prepare('SELECT id FROM users WHERE username=:username AND role=\'teacher\' LIMIT 1');
    $creator->execute(['username'=>(string)$_SESSION['user']['username']]);
    if (!$creator->fetchColumn()) {
        teacherAccountCreateReply(403, ['ok'=>false,'message'=>'Akun guru tidak ditemukan.']);
    }

    $duplicate = $db->prepare('SELECT id FROM users WHERE LOWER(username)=:username OR LOWER(email)=:email LIMIT 1');
    $duplicate->execute(['username'=>$username,'email'=>$email]);
    if ($duplicate->fetchColumn()) {
        teacherAccountCreateReply(409, ['ok'=>false,'message'=>'Nama pengguna atau email sudah digunakan.']);
    }

    $parts = preg_split('/\s+/', $name) ?: [$name];
    $initialParts = array_slice($parts, 0, 2);
    $initials = '';
    foreach ($initialParts as $part) {
        $initials .= function_exists('mb_substr') ? mb_substr($part, 0, 1, 'UTF-8') : substr($part, 0, 1);
    }
    $initials = function_exists('mb_strtoupper') ? mb_strtoupper($initials, 'UTF-8') : strtoupper($initials);

    $userColumns = $db->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('nisn', $userColumns, true)) {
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
    } else {
        $statement = $db->prepare('INSERT INTO users (username,name,email,initials,class_name,role,password_hash) VALUES (:username,:name,:email,:initials,:class_name,:role,:password_hash)');
        $statement->execute([
            'username'=>$username,
            'name'=>$name,
            'email'=>$email,
            'initials'=>$initials,
            'class_name'=>'',
            'role'=>'teacher',
            'password_hash'=>password_hash($password, PASSWORD_DEFAULT),
        ]);
    }
} catch (PDOException $exception) {
    if (($exception->errorInfo[0] ?? null) === '23000') {
        teacherAccountCreateReply(409, ['ok'=>false,'message'=>'Nama pengguna atau email sudah digunakan.']);
    }
    error_log('MutqinSpace teacher account creation database error: ' . $exception->getMessage());
    teacherAccountCreateReply(500, ['ok'=>false,'message'=>'Akun guru belum dapat dibuat. Pastikan database MySQL sudah siap.']);
} catch (Throwable $exception) {
    error_log('MutqinSpace teacher account creation error: ' . $exception->getMessage());
    teacherAccountCreateReply(500, ['ok'=>false,'message'=>'Terjadi kesalahan saat membuat akun guru.']);
}

teacherAccountCreateReply(201, ['ok'=>true,'name'=>$name,'username'=>$username]);
