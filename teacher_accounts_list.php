<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function teacherAccountsListReply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    teacherAccountsListReply(405, ['ok'=>false,'message'=>'Metode permintaan tidak didukung.']);
}
if (empty($_SESSION['user'])) {
    teacherAccountsListReply(401, ['ok'=>false,'message'=>'Silakan masuk kembali.']);
}
if (($_SESSION['user']['role'] ?? '') !== 'teacher') {
    teacherAccountsListReply(403, ['ok'=>false,'message'=>'Daftar email hanya dapat dilihat oleh akun guru.']);
}

try {
    $db = mutqinDb();
    $creator = $db->prepare('SELECT id FROM users WHERE username=:username AND role=\'teacher\' LIMIT 1');
    $creator->execute(['username'=>(string)$_SESSION['user']['username']]);
    if (!$creator->fetchColumn()) {
        teacherAccountsListReply(403, ['ok'=>false,'message'=>'Akun guru tidak ditemukan.']);
    }

    $accounts = $db->query('SELECT name,email FROM users WHERE role=\'teacher\' ORDER BY name,id')->fetchAll();
    teacherAccountsListReply(200, ['ok'=>true,'accounts'=>$accounts]);
} catch (Throwable $exception) {
    error_log('MutqinSpace teacher account list error: ' . $exception->getMessage());
    teacherAccountsListReply(500, ['ok'=>false,'message'=>'Daftar email akun guru belum dapat dimuat.']);
}
