<?php
declare(strict_types=1);

function mutqinIsProduction(): bool
{
    return strtolower(trim((string)(getenv('MUTQIN_ENV') ?: ''))) === 'production';
}

/**
 * MySQL settings for local XAMPP. Override these with environment variables
 * when the app is deployed to another server.
 */
function mutqinDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $hostSetting = getenv('MUTQIN_DB_HOST');
    $databaseSetting = getenv('MUTQIN_DB_NAME');
    $usernameSetting = getenv('MUTQIN_DB_USER');
    $password = getenv('MUTQIN_DB_PASSWORD');
    if (mutqinIsProduction()) {
        foreach ([$hostSetting,$databaseSetting,$usernameSetting,$password] as $settingValue) {
            if ($settingValue === false || trim((string)$settingValue) === '') {
                throw new RuntimeException('Konfigurasi database produksi belum lengkap.');
            }
        }
        if (strtolower(trim((string)$usernameSetting)) === 'root') {
            throw new RuntimeException('Gunakan akun database khusus, bukan root, di lingkungan produksi.');
        }
    }

    $host = $hostSetting ?: '127.0.0.1';
    $port = getenv('MUTQIN_DB_PORT') ?: '3306';
    $database = $databaseSetting ?: 'mutqinspace';
    $username = $usernameSetting ?: 'root';
    if ($password === false) $password = '';

    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $username,
        $password,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]
    );
    return $pdo;
}
