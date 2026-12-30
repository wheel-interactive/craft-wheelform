<?php

namespace wheelform\tests;

use wheelform\tests\Support\Client;
use wheelform\tests\Support\TestCase;

class SubmissionTest extends TestCase
{
    public function testAjaxSubmissionIsSaved(): void
    {
        $id = $this->createForm([
            self::field('fullname'),
            self::field('colors', 'checkbox', ['items' => ['Red', 'Blue']]),
            self::field('sizes', 'select', ['items' => ['S', 'M', 'L'], 'multiple' => 1]),
            self::field('things', 'list'),
        ]);

        $result = $this->decode((new Client())->submit($id, [
            'fullname' => "Ann O'Test <x>", 'colors' => ['Red', 'Blue'], 'sizes' => ['S', 'L'], 'things' => ['a', 'b'],
        ]));

        $this->assertTrue($result['success']);
        $values = [];
        foreach ($this->lastEntry($id)->value as $value) {
            $values[$value->field->name] = $value->value;
        }
        $this->assertEquals(['fullname' => "Ann O'Test <x>", 'colors' => 'Red, Blue', 'sizes' => 'S, L', 'things' => '["a","b"]'], $values);
        $this->assertSame($this->lastEntry($id)->id, $result['entry']['id']);
    }

    public function testPageSubmissionRedirects(): void
    {
        $id = $this->createForm([self::field('fullname')]);

        $html = (string) (new Client())->submit($id, ['fullname' => 'Ann'], ajax: false)->getBody();

        $this->assertStringContainsString('DONE id=' . $this->lastEntry($id)->id, $html);
        $this->assertStringContainsString('flash=[Thanks]', $html);
        $this->assertStringContainsString('fullname=Ann', $html);
    }

    public function testInvalidValues(): void
    {
        $id = $this->createForm([
            self::field('fullname', attributes: ['required' => 1]),
            self::field('email', 'email'),
            self::field('qty', 'number'),
            self::field('pick', 'select', ['items' => ['One'], 'validate' => 1, 'multiple' => 0]),
        ]);

        $result = $this->decode((new Client())->submit($id, ['fullname' => '', 'email' => 'nope', 'qty' => 'x', 'pick' => 'Hacked']));

        $this->assertFalse($result['success']);
        $this->assertEqualsCanonicalizing(['fullname', 'email', 'qty', 'pick'], array_keys($result['errors']));
        $this->assertSame(0, $this->entryCount($id));
    }

    public function testHoneypot(): void
    {
        $id = $this->createForm([self::field('fullname')], ['options' => ['honeypot' => 'trap']]);

        $this->assertArrayHasKey('honeypot', $this->decode((new Client())->submit($id, ['fullname' => 'Bot', 'trap' => 'spam']))['errors']);
        $this->assertTrue($this->decode((new Client())->submit($id, ['fullname' => 'Ann', 'trap' => '']))['success']);
    }

    public function testCsrfTokenIsRequired(): void
    {
        $id = $this->createForm([self::field('fullname')]);

        $response = (new Client())->submit($id, ['fullname' => 'Ann'], without: ['_token', 'CRAFT_CSRF_TOKEN']);

        $this->assertContains($response->getStatusCode(), [400, 419]);
        $this->assertSame(0, $this->entryCount($id));
    }

    public function testInactiveForm(): void
    {
        $id = $this->createForm([self::field('fullname')], ['active' => 0]);

        $this->assertArrayHasKey('form', $this->decode((new Client())->submit($id, ['fullname' => 'Ann']))['errors']);
    }
}
