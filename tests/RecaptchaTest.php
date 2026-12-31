<?php

namespace wheelform\tests;

use wheelform\tests\Support\Client;
use wheelform\tests\Support\TestCase;

/**
 * Uses a small local server in place of Google's
 */
class RecaptchaTest extends TestCase
{
    private const PORT = 8879;

    private static string $folder;

    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$folder = sys_get_temp_dir() . '/wheelform-recaptcha-' . uniqid();
        mkdir(self::$folder);
        file_put_contents(self::$folder . '/verify.php', '<?php file_put_contents(__DIR__ . "/request.json", json_encode($_POST)); readfile(__DIR__ . "/answer");');
        self::$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', self::$folder], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::PORT); $i++) {
            usleep(100000);
        }
        self::config(self::PORT);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        unlink(getcwd() . '/config/wheelform.php');
        array_map('unlink', glob(self::$folder . '/*'));
        rmdir(self::$folder);
    }

    private static function config(int $port): void
    {
        // The file with the port is read on each request, PHP files can be cached
        file_put_contents(self::$folder . '/port', $port);
        file_put_contents(getcwd() . '/config/wheelform.php', "<?php return ['google_recaptcha_url' => 'http://127.0.0.1:' . file_get_contents('" . self::$folder . "/port') . '/verify.php'];");
    }

    private function submitWith(string $answer, mixed $token = 'token', array $settings = []): array
    {
        file_put_contents(self::$folder . '/answer', $answer);
        $id = $this->createForm([self::field('fullname')], ['recaptcha' => 1]);
        $result = [];
        $this->withSettings($settings + ['recaptcha_secret' => 'secret', 'recaptcha_version' => '2'], function() use ($id, $token, &$result) {
            $result = $this->decode((new Client())->submit($id, ['fullname' => 'Ann', 'g-recaptcha-response' => $token]));
        });
        $this->assertSame($result['success'] ? 1 : 0, $this->entryCount($id));

        return $result;
    }

    public function testValidToken(): void
    {
        $this->assertTrue($this->submitWith('{"success": true}')['success']);

        $request = json_decode(file_get_contents(self::$folder . '/request.json'), true);
        $this->assertSame(['secret', 'token'], [$request['secret'], $request['response']]);
    }

    public function testScore(): void
    {
        $settings = ['recaptcha_version' => '3', 'recaptcha_min_score' => 0.5];

        $this->assertTrue($this->submitWith('{"success": true, "score": 0.9}', settings: $settings)['success']);
        $this->assertArrayHasKey('recaptcha', $this->submitWith('{"success": true, "score": 0.1}', settings: $settings)['errors']);
        $this->assertArrayHasKey('recaptcha', $this->submitWith('{"success": true}', settings: $settings)['errors']);
    }

    public function testRefusedToken(): void
    {
        $this->assertArrayHasKey('recaptcha', $this->submitWith('{"success": false}')['errors']);
        $this->assertArrayHasKey('recaptcha', $this->submitWith('{"success": true}', ['a', 'b'])['errors']);
        $this->assertArrayHasKey('recaptcha', $this->submitWith('{"success": true}', settings: ['recaptcha_secret' => ''])['errors']);
    }

    public function testServiceIsDown(): void
    {
        $this->assertArrayHasKey('recaptcha', $this->submitWith('<html>Error</html>')['errors']);
        self::config(1);
        try {
            $this->assertArrayHasKey('recaptcha', $this->submitWith('')['errors']);
        } finally {
            self::config(self::PORT);
        }
    }
}
