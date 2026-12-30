<?php

namespace wheelform\tests;

use wheelform\tests\Support\Client;
use wheelform\tests\Support\TestCase;

class EntriesTest extends TestCase
{
    public function testListAndEntryPages(): void
    {
        $id = $this->createForm([self::field('fullname'), self::field('about', 'textarea')]);
        (new Client())->submit($id, ['fullname' => 'Ann <x>', 'about' => 'line1']);
        $entry = $this->lastEntry($id);

        $list = (string) $this->admin()->get("/admin/wheelform/form/$id/entries")->getBody();
        $this->assertStringContainsString('line1', $list);
        $this->assertStringNotContainsString('Ann <x>', $list);

        $this->assertStringContainsString('line1', (string) $this->admin()->get("/admin/wheelform/entry/$entry->id")->getBody());
        $this->assertEquals(1, $this->lastEntry($id)->read);
    }

    public function testUpdateAndDelete(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Ann']);
        $entry = $this->lastEntry($id);

        $this->decode($this->admin()->form('/admin/actions/wheelform/entries/update-entries', ['message_id' => [$entry->id], 'read_status' => 1]));
        $this->assertEquals(1, $this->lastEntry($id)->read);
        $this->decode($this->admin()->form('/admin/actions/wheelform/entries/delete-entry', ['entry_id' => $entry->id]));
        $this->assertSame(0, $this->entryCount($id));
    }

    public function testExport(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Ann']);

        $export = $this->decode($this->admin()->json('/admin/actions/wheelform/entries/export', ['params' => ['form_id' => $id]]));
        $csv = (string) $this->admin()->get('/admin/actions/wheelform/entries/download-file', ['filename' => $export['csvFile']])->getBody();

        $this->assertStringContainsString('Fullname', $csv);
        $this->assertStringContainsString('Ann', $csv);
    }

    public function testPermissions(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Ann']);
        $entry = $this->lastEntry($id);
        $limited = $this->limited();

        $this->assertSame(200, $limited->get('/admin/wheelform/form/1/entries')->getStatusCode());
        foreach (["form/$id/entries", "entry/$entry->id", "form/edit/$id", 'form/edit/1', 'form/new'] as $page) {
            $this->assertSame(403, $limited->get("/admin/wheelform/$page")->getStatusCode(), $page);
        }
        $this->decode($limited->form('/admin/actions/wheelform/entries/delete-entry', ['entry_id' => $entry->id]), 403);
        $this->decode($limited->json('/admin/wheelform/form/save', self::formData([], ['id' => $id])), 403);
        $this->decode($limited->json('/admin/wheelform/form/delete', ['id' => $id]), 403);
        $this->decode($limited->json('/admin/actions/wheelform/entries/export', ['params' => ['form_id' => $id]]), 403);
        $this->assertSame(1, $this->entryCount($id));
    }

    public function testActionsNeedAControlPanelRequest(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Ann']);

        $this->admin()->form('/actions/wheelform/entries/delete-entry', ['entry_id' => $this->lastEntry($id)->id]);

        $this->assertSame(1, $this->entryCount($id));
    }
}
