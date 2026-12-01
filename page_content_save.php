<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_notifications.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function pageContentReply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') pageContentReply(405, ['ok'=>false, 'message'=>'Metode permintaan tidak didukung.']);
if (($_SESSION['user']['role'] ?? '') !== 'teacher') pageContentReply(403, ['ok'=>false, 'message'=>'Hanya akun guru yang dapat mengubah isi halaman.']);
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($payload['csrfToken'] ?? ''))) {
    pageContentReply(403, ['ok'=>false, 'message'=>'Sesi berakhir. Muat ulang halaman lalu coba lagi.']);
}
$page = (string)($payload['page'] ?? '');
$allowedPages = ['beranda','kelas','materi','tugas','informasi','leaderboard','bantuan'];
$classId = null;
$className = '';
$teacherName = (string)($_SESSION['user']['name'] ?? 'Guru');
if (preg_match('/^class_(\d+)_informasi$/', $page, $matches)) {
    $classId = (int)$matches[1];
    try {
        $owner = mutqinDb()->prepare('SELECT cg.class_name,teacher.name AS teacher_name FROM class_groups cg JOIN users teacher ON teacher.id=cg.teacher_id WHERE cg.id=:class_id AND teacher.username=:username AND teacher.role=\'teacher\' LIMIT 1');
        $owner->execute(['class_id'=>$classId,'username'=>(string)$_SESSION['user']['username']]);
        $targetClass = $owner->fetch();
        if (!$targetClass) pageContentReply(403, ['ok'=>false,'message'=>'Kamu tidak memiliki akses mengelola informasi kelas ini.']);
        $className = (string)$targetClass['class_name'];
        $teacherName = (string)$targetClass['teacher_name'];
    } catch (Throwable $exception) {
        error_log('MutqinSpace class information access error: ' . $exception->getMessage());
        pageContentReply(503, ['ok'=>false,'message'=>'Database kelas belum dapat diakses.']);
    }
} elseif (!in_array($page, $allowedPages, true)) pageContentReply(422, ['ok'=>false, 'message'=>'Halaman tujuan tidak valid.']);
$path = __DIR__ . '/storage/page_content.json';
$allContent = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
if (!is_array($allContent)) pageContentReply(500, ['ok'=>false, 'message'=>'Data isi halaman tidak dapat dibaca.']);
if (!isset($allContent[$page]) || !is_array($allContent[$page])) $allContent[$page] = [];
$action = (string)($payload['action'] ?? 'save');
$id = (string)($payload['id'] ?? '');
$index = null;
$notificationItem = null;
foreach ($allContent[$page] as $key => $item) if (($item['id'] ?? '') === $id && $id !== '') { $index = $key; break; }

if ($action === 'delete') {
    if ($index === null) pageContentReply(404, ['ok'=>false, 'message'=>'Konten yang ingin dihapus tidak ditemukan.']);
    array_splice($allContent[$page], $index, 1);
} elseif ($action === 'save') {
    $category = trim((string)($payload['category'] ?? ''));
    $title = trim((string)($payload['title'] ?? ''));
    $body = trim((string)($payload['body'] ?? ''));
    $length = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    if ($title === '' || $length($title) > 120 || $body === '' || $length($body) > 10000 || $length($category) > 40) {
        pageContentReply(422, ['ok'=>false, 'message'=>'Isi judul dan konten. Judul maksimal 120 karakter dan isi maksimal 10.000 karakter.']);
    }
    if ($index === null) {
        $id = 'content_' . bin2hex(random_bytes(8));
        $notificationItem = ['id'=>$id, 'category'=>$category, 'title'=>$title, 'body'=>$body];
        $allContent[$page][] = $notificationItem;
    } else {
        $notificationItem = ['id'=>$id, 'category'=>$category, 'title'=>$title, 'body'=>$body];
        $allContent[$page][$index] = $notificationItem;
    }
} else {
    pageContentReply(422, ['ok'=>false, 'message'=>'Aksi tidak dikenal.']);
}

$encoded = json_encode($allContent, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
if ($encoded === false || file_put_contents($path, $encoded, LOCK_EX) === false) pageContentReply(500, ['ok'=>false, 'message'=>'Isi halaman belum bisa disimpan. Periksa izin tulis folder storage.']);

$emailNotice = null;
if ($action === 'save' && ($classId !== null || $page === 'informasi')) {
    try {
        $recipientSql = 'SELECT DISTINCT student.email FROM class_memberships cm JOIN users student ON student.id=cm.student_id JOIN class_groups target ON target.id=cm.class_group_id JOIN users teacher ON teacher.id=target.teacher_id WHERE teacher.username=:teacher_username AND teacher.role=\'teacher\' AND student.role=\'student\' AND TRIM(COALESCE(student.email,\'\'))<>\'\'';
        $recipientParams = ['teacher_username'=>(string)$_SESSION['user']['username']];
        if ($classId !== null) {
            $recipientSql .= ' AND cm.class_group_id=:class_id';
            $recipientParams['class_id'] = $classId;
        }
        $recipientsQuery = mutqinDb()->prepare($recipientSql);
        $recipientsQuery->execute($recipientParams);
        $recipients = array_column($recipientsQuery->fetchAll(), 'email');
        $notificationScope = $classId !== null ? 'kelas ' . $className : 'semua kelas';
        if (!$recipients) {
            $emailNotice = ['status'=>'no_recipients','sent'=>0,'message'=>'Informasi tersimpan, tetapi belum ada siswa dengan email di ' . $notificationScope . '.'];
        } else {
            $smtpSettings = mutqinSmtpSettings();
            $configurationError = mutqinSmtpValidationError($smtpSettings);
            if (!mutqinSmtpIsConfigured($smtpSettings)) {
                $emailNotice = ['status'=>'not_configured','sent'=>0,'message'=>'Informasi tersimpan, tetapi email belum dikirim. ' . $configurationError];
            } else {
                $delivery = mutqinSendInformationNotification(
                    $recipients,
                    $notificationItem ?? [],
                    $classId !== null ? $className : 'semua kelas',
                    $teacherName
                );
                if ($delivery['sent'] > 0 && $delivery['failed'] === 0) {
                    $emailNotice = ['status'=>'sent','sent'=>$delivery['sent'],'message'=>'Informasi tersimpan dan notifikasi email dikirim ke ' . $delivery['sent'] . ' alamat di ' . $notificationScope . '.'];
                } elseif ($delivery['sent'] > 0) {
                    $emailNotice = ['status'=>'partial','sent'=>$delivery['sent'],'failed'=>$delivery['failed'],'message'=>'Informasi tersimpan; email terkirim ke ' . $delivery['sent'] . ' alamat di ' . $notificationScope . ', tetapi ' . $delivery['failed'] . ' alamat gagal menerima notifikasi.'];
                } else {
                    $emailNotice = ['status'=>'failed','sent'=>0,'failed'=>$delivery['failed'],'message'=>'Informasi tersimpan, tetapi tidak ada email yang berhasil dikirim. Periksa alamat email siswa dan konfigurasi SMTP.'];
                }
            }
        }
    } catch (Throwable $exception) {
        error_log('MutqinSpace class information email delivery failed: ' . $exception->getMessage());
        $emailNotice = ['status'=>'failed','sent'=>0,'message'=>'Informasi tersimpan, tetapi email gagal dikirim. Periksa konfigurasi dan koneksi SMTP.'];
    }
}

pageContentReply(200, ['ok'=>true,'items'=>$allContent[$page],'emailNotice'=>$emailNotice]);