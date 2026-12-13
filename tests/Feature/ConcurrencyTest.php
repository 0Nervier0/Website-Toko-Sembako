<?php

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Beberapa pembeli memesan stok terakhir pada saat yang SAMA (permintaan paralel ke server sungguhan).
 * Hanya satu yang boleh berhasil. Memakai server bawaan PHP dengan beberapa worker,
 * sehingga tes ini dilewati di Windows (fitur worker tidak tersedia di sana).
 */
class ConcurrencyTest extends TestCase
{
    public function test_pesanan_bersamaan_untuk_stok_terakhir_hanya_satu_berhasil(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('curl_multi_init')) {
            $this->markTestSkipped('Butuh server PHP multi-worker (Linux/macOS) dan ekstensi curl.');
        }
        $root = dirname(__DIR__, 2);
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $db = tempnam(sys_get_temp_dir(), 'toko-race-').'.sqlite';
        touch($db);
        $env = [
            'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LIMIT_ORDER' => '1000',
            'ADMIN_PASSWORD' => 'rahasia-uji-123', 'BCRYPT_ROUNDS' => '4', 'PHP_CLI_SERVER_WORKERS' => '6',
        ];
        $migrate = new Process([$php, 'artisan', 'migrate', '--seed', '--force', '--no-interaction'], $root, $env);
        $migrate->mustRun();
        (new PDO('sqlite:'.$db))->exec("UPDATE products SET stock = 1 WHERE id = 'beras'");

        $port = 18000 + random_int(0, 999);
        $server = new Process([$php, '-S', "127.0.0.1:$port", $root.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], $root.'/public', $env);
        $server->start();
        try {
            $up = false;
            for ($i = 0; $i < 50 && ! $up; $i++) {
                usleep(100_000);
                $up = @file_get_contents("http://127.0.0.1:$port/api/health") !== false;
            }
            $this->assertTrue($up, 'Server uji tidak menyala: '.$server->getErrorOutput());

            $tomorrow = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->modify('+1 day')->format('Y-m-d');
            $body = json_encode([
                'customer' => ['name' => 'Bu Ani', 'phone' => '0812 3456 7890', 'address' => 'Jl. Melati No. 5'],
                'delivery' => ['type' => 'scheduled', 'date' => $tomorrow, 'time' => '10:00'],
                'payment' => 'Tunai saat diterima', 'items' => [['id' => 'beras', 'qty' => 1]],
            ]);
            $mh = curl_multi_init();
            $handles = [];
            for ($i = 0; $i < 5; $i++) {
                $h = curl_init("http://127.0.0.1:$port/api/orders");
                curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '']);
                curl_multi_add_handle($mh, $h);
                $handles[] = $h;
            }
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh);
                }
            } while ($running && $status === CURLM_OK);
            $codes = array_map(fn ($h) => curl_getinfo($h, CURLINFO_HTTP_CODE), $handles);
            sort($codes);
            $this->assertSame([201, 409, 409, 409, 409], $codes, implode("\n", array_map('curl_multi_getcontent', $handles)));
            $pdo = new PDO('sqlite:'.$db);
            $this->assertSame(0, (int) $pdo->query("SELECT stock FROM products WHERE id = 'beras'")->fetchColumn());
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
        } finally {
            $server->stop(1);
            foreach ([$db, "$db-wal", "$db-shm", substr($db, 0, -7)] as $f) {
                @unlink($f);
            }
        }
    }
}
