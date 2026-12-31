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

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8">' . $html);

        return new \DOMXPath($document);
    }

    public function testErrorsAndValuesStayWithTheirForm(): void
    {
        $fields = fn() => [self::field('fullname'), self::field('email', 'email', attributes: ['required' => 1])];
        $sent = $this->createForm($fields());
        $other = $this->createForm($fields());

        $html = (string) (new Client())->submit($sent, ['fullname' => 'Ann', 'email' => 'nope'], ajax: false, query: "&other=$other")->getBody();

        $xpath = $this->xpath($html);
        $this->assertStringContainsString('email', $xpath->evaluate('string(//*[@id="errors"])'));
        $this->assertSame('[]', $xpath->evaluate('string(//*[@id="other-errors"])'));
        $this->assertSame('Ann', $xpath->evaluate('string(//form[1]//input[@name="fullname"]/@value)'));
        $this->assertSame('', $xpath->evaluate('string(//*[@id="other"]//input[@name="fullname"]/@value)'));
    }

    public function testSelectOptions(): void
    {
        $items = ['5" <b>pipe</b>', 'Tom & Ann', 'Other'];
        $id = $this->createForm([
            self::field('sizes', 'select', ['items' => $items, 'multiple' => 1, 'validate' => 1, 'display_required_attribute' => 1]),
            self::field('fullname', attributes: ['required' => 1]),
        ]);

        $html = (string) (new Client())->submit($id, ['sizes' => [$items[0], $items[1]], 'fullname' => ''], ajax: false)->getBody();

        $xpath = $this->xpath($html);
        $values = fn(string $query) => array_map(fn($node) => $node->nodeValue, iterator_to_array($xpath->query($query)));
        $this->assertSame($items, $values('//select/option/@value'));
        $this->assertSame([$items[0], $items[1]], $values('//select/option[@selected]/@value'));
        $this->assertCount(0, $xpath->query('//select[@required]'), 'the field is not required');
    }

    public function testConsentHasOneId(): void
    {
        $id = $this->createForm([self::field('agree', 'consent', ['consent_message' => 'I <b>agree</b>'])]);

        $xpath = $this->xpath((string) (new Client())->get("/wf-test?form=$id")->getBody());

        $input = $xpath->evaluate('string(//input[@type="checkbox"]/@id)');
        $this->assertCount(1, $xpath->query("//*[@id='$input']"));
        $this->assertSame('agree', $xpath->evaluate("string(//label[@for='$input']/b)"));
    }

    public function testListMustBeAList(): void
    {
        $id = $this->createForm([self::field('things', 'list', attributes: ['required' => 1])]);

        $result = $this->decode((new Client())->submit($id, ['things' => 'text']));

        $this->assertStringContainsString('must be an array', $result['errors']['things'][0] ?? '');
    }

    public function testFormNameCanBeSet(): void
    {
        $service = new \wheelform\services\FormService(['id' => $this->createForm([self::field('fullname')])]);
        $this->assertSame('Test Form', $service->getName());

        $service->setConfig(['name' => 'Contact us']);

        $this->assertSame('Contact us', $service->getName());
        $this->assertSame(0, (new \wheelform\db\Form())->getEntryCount());
    }
}
