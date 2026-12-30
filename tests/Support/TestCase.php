<?php

namespace wheelform\tests\Support;

use Craft;
use Psr\Http\Message\ResponseInterface;
use wheelform\db\Form;
use wheelform\db\FormField;
use wheelform\db\Message;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    private static array $clients = [];

    private array $formIds = [];

    protected function tearDown(): void
    {
        Form::deleteAll(['id' => $this->formIds]);
        $this->formIds = [];
        parent::tearDown();
    }

    protected function admin(): Client
    {
        return self::$clients['admin'] ??= Client::login('admin');
    }

    protected function limited(): Client
    {
        return self::$clients['limited'] ??= Client::login('limited');
    }

    protected static function field(string $name, string $type = 'text', array $options = [], array $attributes = []): array
    {
        static $order = 0;

        return $attributes + [
            'name' => $name,
            'type' => $type,
            'required' => 0,
            'index_view' => 1,
            'order' => ++$order,
            'active' => 1,
            'options' => $options,
        ];
    }

    protected static function formData(array $fields, array $attributes = []): array
    {
        return $attributes + [
            'id' => null,
            'name' => 'Test Form',
            'to_email' => 'owner@example.com',
            'active' => 1,
            'send_email' => 0,
            'recaptcha' => 0,
            'save_entry' => 1,
            'options' => [],
            'fields' => $fields,
        ];
    }

    /** Saves the form like the form builder does */
    protected function saveForm(array $data): array
    {
        $response = $this->admin()->json('/admin/wheelform/form/save', $data);
        $result = $this->decode($response);
        if (!empty($result['form_id'])) {
            $this->formIds[] = $result['form_id'];
        }

        return $result;
    }

    protected function createForm(array $fields, array $attributes = []): int
    {
        $result = $this->saveForm(self::formData($fields, $attributes));
        $this->assertTrue($result['success'] ?? false, json_encode($result));

        return $result['form_id'];
    }

    /** What the form builder loads */
    protected function loadForm(int $id): array
    {
        $response = $this->admin()->get('/admin', ['action' => 'wheelform/form/get-settings', 'form_id' => $id], ['Accept' => 'application/json']);
        $data = $this->decode($response);

        return is_string($data) ? json_decode($data, true) : $data;
    }

    protected function decode(ResponseInterface $response, int $status = 200): mixed
    {
        $body = (string) $response->getBody();
        $this->assertSame($status, $response->getStatusCode(), substr(strip_tags($body), 0, 600));

        $this->assertJson($body, substr(strip_tags($body), 0, 600));

        return json_decode($body, true);
    }

    /** @return FormField[] */
    protected function fields(int $formId): array
    {
        return FormField::find()->where(['form_id' => $formId])->orderBy(['id' => SORT_ASC])->all();
    }

    protected function lastEntry(int $formId): ?Message
    {
        return Message::find()->where(['form_id' => $formId])->orderBy(['id' => SORT_DESC])->one();
    }

    protected function entryCount(int $formId): int
    {
        return (int) Message::find()->where(['form_id' => $formId])->count();
    }

    protected function clearMail(): void
    {
        $this->mailpit()->delete('/api/v1/messages');
    }

    /** @return array messages, oldest first, with their text, html and attachments */
    protected function mail(): array
    {
        $list = json_decode((string) $this->mailpit()->get('/api/v1/messages')->getBody(), true)['messages'];

        return array_map(
            fn($message) => json_decode((string) $this->mailpit()->get('/api/v1/message/' . $message['ID'])->getBody(), true),
            array_reverse($list)
        );
    }

    private function mailpit(): \GuzzleHttp\Client
    {
        return new \GuzzleHttp\Client(['base_uri' => getenv('MAILPIT_URL') ?: 'http://127.0.0.1:8025']);
    }

    /** Changes plugin settings while the callback runs */
    protected function withSettings(array $settings, callable $callback): void
    {
        $this->withProjectConfig('plugins.wheelform.settings', $settings, $callback);
    }

    protected function withProjectConfig(string $path, array $values, callable $callback): void
    {
        $config = Craft::$app->getProjectConfig();
        $original = $config->get($path);
        $save = function(?array $data) use ($config, $path) {
            $config->set($path, $data);
            $config->saveModifiedConfigData();
        };
        $save($values + ($original ?? []));
        try {
            $callback();
        } finally {
            $save($original);
        }
    }
}
