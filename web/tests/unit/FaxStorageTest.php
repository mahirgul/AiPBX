<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/FaxStorage.php';

/** Faxes in the S3 bucket (#69): keys, types, the setting, local removal. */
final class FaxStorageTest extends TestCase
{
    public function testKeysTypesAndSetting(): void
    {
        $this->assertSame('', FaxStorage::keyFor('/etc/passwd'));
        $this->assertSame('application/pdf', FaxStorage::contentType('/var/www/faxes/in/fax_1.pdf'));
        $this->assertSame('image/tiff', FaxStorage::contentType('/var/www/faxes/in/fax_1.TIF'));
        $v = FileStorageService::validate([
            'storage_backend' => 's3', 'faxes_storage' => 's3', 'storage_s3_bucket' => 'pbx-files',
            'storage_s3_access_key' => 'AKIAEXAMPLE', 'storage_s3_secret_key' => 'secret',
        ], '');
        $this->assertSame('s3', $v['faxes_storage']);
        $this->assertSame('local', $v['recordings_storage'], 'each kind is chosen on its own');
        $this->assertSame('local', FileStorageService::validate(['storage_backend' => 'local', 'faxes_storage' => 's3'], '')['faxes_storage']);
    }

    public function testRemoveAndLocalForFilesOnTheDisk(): void
    {
        $file = tempnam(FAX_STORAGE_PATH, 'fax');
        $outside = tempnam(sys_get_temp_dir(), 'unrelated-fax');
        try {
            $this->assertSame($file, FaxStorage::local($file));
            $this->assertSame('deleted', FaxStorage::remove($file));
            $this->assertSame('missing', FaxStorage::remove($file));
            $this->assertNull(FaxStorage::local($file));
            $this->assertSame('retry', FaxStorage::remove($outside));
            $this->assertFileExists($outside);
            $this->assertNull(FaxStorage::local('s3:recordings/x.mp3'));
            $this->assertSame('retry', FaxStorage::remove('s3:recordings/x.mp3'));
            $this->assertSame('missing', FaxStorage::remove(''));
            $this->assertSame('missing', FaxStorage::remove(null));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            unlink($outside);
        }
    }

    public function testPruneKeepsSharedFilesAndRetriesBucketFailure(): void
    {
        $path = 's3:faxes/retention-' . bin2hex(random_bytes(5)) . '.pdf';
        $mock = <<<'MOCK'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
foreach (['502 Bad Gateway', '200 OK'] as $status) {
    $request = stream_socket_accept($server, 15);
    if ($request === false) exit(1);
    stream_set_timeout($request, 3);
    if (!str_starts_with((string) fgets($request), 'DELETE /api/internal/files?key=faxes%2Fretention-')) exit(2);
    while (($line = fgets($request)) !== false && trim($line) !== '') {}
    fwrite($request, "HTTP/1.1 {$status}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($request);
}
MOCK;
        $server = proc_open([PHP_BINARY, '-r', $mock], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($server);
        $previousPort = getenv('CHAT_PORT');
        $db = getDB();
        $db->beginTransaction();
        try {
            stream_set_timeout($pipes[1], 3);
            $address = trim((string) fgets($pipes[1]));
            $this->assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', $address);
            putenv('CHAT_PORT=' . substr($address, strlen('127.0.0.1:')));

            $file = tempnam(FAX_STORAGE_PATH, 'shared-fax');
            $insert = $db->prepare("INSERT INTO fax_sent
                (user_id, sender_extension, destination_number, pdf_path, tif_path, status, created_at)
                VALUES (1, '100', '48210199005', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))");
            $insert->execute([$path, $file, 'SUCCESS', 5]);
            $old = (int) $db->lastInsertId();
            $insert->execute(['', $file, 'PENDING', 5]);
            $pending = (int) $db->lastInsertId();
            $query = $db->prepare('SELECT pdf_path FROM fax_sent WHERE id = ?');

            $result = FaxStorage::prune($db, 2);
            $this->assertGreaterThanOrEqual(1, $result['pending']);
            $query->execute([$old]);
            $this->assertSame($path, $query->fetchColumn());

            FaxStorage::prune($db, 2);
            $query->execute([$old]);
            $this->assertFalse($query->fetchColumn());
            $query->execute([$pending]);
            $this->assertSame('', $query->fetchColumn());
            $this->assertFileExists($file);
        } finally {
            $db->rollBack();
            if (isset($file) && is_file($file)) {
                unlink($file);
            }
            putenv($previousPort === false ? 'CHAT_PORT' : 'CHAT_PORT=' . $previousPort);
            fclose($pipes[1]);
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testDeleteRecordReportsBusyWhenStorageLockIsHeld(): void
    {
        $db = getDB();
        $db->beginTransaction();
        $other = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        try {
            $db->prepare("INSERT INTO fax_sent
                (user_id, sender_extension, destination_number, pdf_path, tif_path, status, created_at)
                VALUES (1, '100', '48210199006', '', '', 'SUCCESS', NOW())")->execute();
            $id = (int) $db->lastInsertId();

            $locked = $other->prepare("SELECT GET_LOCK('aipbx.fax-storage', 0)");
            $locked->execute();
            $this->assertSame(1, (int) $locked->fetchColumn());

            $this->assertSame('busy', FaxStorage::deleteRecord($db, 'fax_sent', $id, 0));
            $exists = $db->prepare('SELECT 1 FROM fax_sent WHERE id = ?');
            $exists->execute([$id]);
            $this->assertSame(1, (int) $exists->fetchColumn());
        } finally {
            $other->exec("DO RELEASE_LOCK('aipbx.fax-storage')");
            $db->rollBack();
        }
    }

    public function testRemoteSchemeHandlingForSentViewAndDownloadApi(): void
    {
        $sentView = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/fax_sent/index.php');
        $this->assertStringContainsString("BucketFiles::isRemote(\$fax['pdf_path'])", $sentView, 'SFTP-archived sent faxes must stay downloadable');

        $downloadApi = (string) file_get_contents(dirname(__DIR__, 2) . '/api/fax_download.php');
        $this->assertStringContainsString("BucketFiles::passthru(\$fax['pdf_path'],", $downloadApi, 'download API must preserve scheme prefix (s3:/sftp:)');
    }
}
