<?php

namespace wheelform\tests;

use wheelform\tests\Support\Client;
use wheelform\tests\Support\TestCase;

class EmailTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clearMail();
    }

    private function emailForm(array $options = [], array $attributes = []): int
    {
        return $this->createForm([
            self::field('email', 'email', ['is_reply_to' => 1, 'is_user_notification_field' => 1]),
            self::field('fullname'),
            self::field('doc', 'file'),
        ], $attributes + ['send_email' => 1, 'to_email' => 'one@example.com, two@example.com', 'options' => $options]);
    }

    public function testEmailsAreSent(): void
    {
        $id = $this->emailForm([
            'email_subject' => 'Hello [fullname]',
            'user_notification' => 1,
            'user_notification_subject' => 'Copy for [fullname]',
            'user_notification_message' => 'Thanks [fullname]',
        ]);

        (new Client())->submit($id, ['email' => 'ann@example.com', 'fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]);

        $mail = $this->mail();
        $this->assertSame(['one@example.com', 'two@example.com', 'ann@example.com'], array_map(fn($m) => $m['To'][0]['Address'], $mail));
        $this->assertSame(['Hello Ann', 'Hello Ann', 'Copy for Ann'], array_column($mail, 'Subject'));
        $this->assertSame('ann@example.com', $mail[0]['ReplyTo'][0]['Address']);
        $this->assertSame('noreply@example.com', $mail[0]['From']['Address']);
        $this->assertCount(1, $mail[0]['Attachments']);
        $this->assertStringContainsString('Thanks Ann', $mail[2]['HTML']);
        $this->assertNull($this->lastEntry($id)->getEmailError());
    }

    public function testMissingFromAddressUsesTheSystemOne(): void
    {
        $id = $this->emailForm();

        $this->withSettings(['from_email' => '', 'success_message' => ''], function() use ($id) {
            $result = $this->decode((new Client())->submit($id, ['email' => 'ann@example.com', 'fullname' => 'Ann']));
            $this->assertTrue($result['success']);
        });

        $this->assertSame(1, $this->entryCount($id));
        $this->assertCount(2, $this->mail());
    }

    public function testBrokenEmailKeepsTheEntryAndCanBeResent(): void
    {
        $id = $this->emailForm();
        $values = ['email' => 'ann@example.com', 'fullname' => 'Ann'];

        $this->withBrokenMail(function() use ($id, $values) {
            $result = $this->decode((new Client())->submit($id, $values));
            $this->assertTrue($result['success']);
        });

        $entry = $this->lastEntry($id);
        $this->assertNotEmpty($entry->getEmailError());
        $this->assertCount(0, $this->mail());
        $list = (string) $this->admin()->get("/admin/wheelform/form/$id/entries")->getBody();
        $this->assertStringContainsString('wheelform-email-failed', $list);
        $page = (string) $this->admin()->get('/admin/wheelform/entry/' . $entry->id)->getBody();
        $this->assertStringContainsString('resend-email', $page);

        $this->decode($this->limited()->form('/admin/actions/wheelform/entries/resend-email', ['entry_id' => $entry->id]), 403);
        $result = $this->decode($this->admin()->form('/admin/actions/wheelform/entries/resend-email', ['entry_id' => $entry->id]));

        $this->assertTrue($result['success']);
        $mail = $this->mail();
        $this->assertCount(2, $mail);
        $this->assertStringContainsString('Ann', $mail[0]['HTML']);
        $this->assertNull($this->lastEntry($id)->getEmailError());
    }

    public function testVisitorIsToldWhenTheMessageWouldBeLost(): void
    {
        $id = $this->emailForm(attributes: ['save_entry' => 0]);

        $this->withBrokenMail(function() use ($id) {
            $result = $this->decode((new Client())->submit($id, ['email' => 'ann@example.com', 'fullname' => 'Ann']));
            $this->assertFalse($result['success']);
            $this->assertArrayHasKey('form', $result['errors']);
        });
    }

    /** Uses a port that nothing answers on */
    private function withBrokenMail(callable $callback): void
    {
        $this->withProjectConfig('email', [
            'transportSettings' => ['host' => '127.0.0.1', 'port' => '1', 'useAuthentication' => false],
        ], $callback);
    }
}
