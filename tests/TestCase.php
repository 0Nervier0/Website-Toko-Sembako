<?php

namespace Tests;

use App\Services\AdminAuth;
use Database\Seeders\ShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected string $seeder = ShopSeeder::class;

    public const PASSWORD = 'rahasia-uji-123';

    // 12.00 WIB = 05.00 UTC
    public const NOON = '2026-12-10T05:00:00Z';

    protected string $uploads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploads = sys_get_temp_dir().'/toko-test-'.bin2hex(random_bytes(4));
        mkdir($this->uploads, 0777, true);
        config([
            'toko.uploads_path' => $this->uploads,
            'toko.login_delay_ms' => 0,
            'toko.limits' => ['login' => 5, 'order' => 100000, 'status' => 100000],
        ]);
        AdminAuth::ensureAdmin(self::PASSWORD, fn () => null);
        $this->at(self::NOON);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (glob($this->uploads.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->uploads);
        parent::tearDown();
    }

    protected function at(string $iso): void
    {
        Carbon::setTestNow(Carbon::parse($iso));
    }

    /** Permintaan ke API, mirip helper http() pada tes Node.js. */
    protected function api(string $method, string $path, mixed $body = null, ?string $cookie = null, bool $admin = false): TestResponse
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $content = null;
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        if ($admin) {
            $server['HTTP_X_REQUESTED_WITH'] = 'fetch';
        }
        $cookies = $cookie ? ['sid' => $cookie] : [];

        return $this->call($method, $path, [], $cookies, [], $server, $content);
    }

    protected function login(): string
    {
        $r = $this->api('POST', '/api/admin/login', ['password' => self::PASSWORD]);
        $r->assertStatus(200);
        foreach ($r->headers->getCookies() as $c) {
            if ($c->getName() === 'sid') {
                return $c->getValue();
            }
        }
        $this->fail('Cookie sesi tidak ada');
    }

    protected function stockOf(string $id): int
    {
        return (int) DB::table('products')->where('id', $id)->value('stock');
    }

    protected function validOrder(array $over = []): array
    {
        return array_merge([
            'customer' => ['name' => 'Bu Ani', 'phone' => '0812 3456 7890', 'address' => 'Jl. Melati No. 5, RT 02/RW 03'],
            'delivery' => ['type' => 'instant'],
            'payment' => 'Tunai saat diterima',
            'note' => '',
            'items' => [['id' => 'minyak', 'qty' => 1]],
        ], $over);
    }

    protected function order(array $over = []): TestResponse
    {
        return $this->api('POST', '/api/orders', $this->validOrder($over));
    }
}
