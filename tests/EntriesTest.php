<?php

namespace wheelform\tests;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\StringHelper;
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

    private function export(int $id): array
    {
        $export = $this->decode($this->admin()->json('/admin/actions/wheelform/entries/export', ['params' => ['form_id' => $id]]));
        $csv = (string) $this->admin()->get('/admin/actions/wheelform/entries/download-file', ['filename' => $export['csvFile']])->getBody();

        return array_map(fn($line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
    }

    public function testExportHasNoFormulas(): void
    {
        $values = [
            'a' => '=HYPERLINK("http://example.com","x")', 'b' => '+cmd|1', 'c' => '@SUM(1)', 'd' => '-2+3+cmd', 'e' => "\t=1+1",
            'f' => '+1 (555) 123-4567', 'g' => '-12.5', 'h' => 'say \\",=1+1', 'i' => 'a=b',
        ];
        $id = $this->createForm(array_map(fn($name) => self::field($name), array_keys($values)));
        (new Client())->submit($id, $values);

        [, $row] = $this->export($id);

        $this->assertSame([
            "'" . $values['a'], "'" . $values['b'], "'" . $values['c'], "'" . $values['d'], "'" . $values['e'],
            $values['f'], $values['g'], $values['h'], $values['i'],
        ], array_slice($row, 1, -1));
    }

    public function testExportFollowsTheFormOrder(): void
    {
        $id = $this->createForm([
            self::field('second', attributes: ['order' => 2]),
            self::field('first', attributes: ['order' => 1]),
        ]);
        (new Client())->submit($id, ['first' => '1st', 'second' => '2nd']);

        [$header, $row] = $this->export($id);

        $this->assertSame(['id', 'First', 'Second', 'Date Created'], $header);
        $this->assertSame(['1st', '2nd'], array_slice($row, 1, 2));
    }

    public function testPurgeSucceeds(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Old']);
        $this->lastEntry($id)->updateAttributes(['dateCreated' => '2001-01-01 00:00:00']);
        (new Client())->submit($id, ['fullname' => 'New']);
        $config = getcwd() . '/config/wheelform.php';
        file_put_contents($config, "<?php return ['purgeMessages' => true, 'purgeMessagesDays' => 3650];");
        try {
            exec('php craft wheelform/message/purge 2>&1', $output, $code);
        } finally {
            unlink($config);
        }

        $this->assertSame(0, $code, implode("\n", $output));
        $this->assertSame(1, $this->entryCount($id));
    }

    public function testDeletingASiteKeepsItsFormsAndEntries(): void
    {
        $id = $this->createForm([self::field('fullname')]);
        (new Client())->submit($id, ['fullname' => 'Ann']);
        $db = Craft::$app->getDb();
        $site = (new Query())->from(Table::SITES)->one();
        unset($site['id']);
        $db->createCommand()->insert(Table::SITES, ['primary' => false, 'handle' => 'old', 'uid' => StringHelper::UUID()] + $site)->execute();
        $db->createCommand()->update('{{%wheelform_forms}}', ['site_id' => $db->getLastInsertID(Table::SITES)], ['id' => $id])->execute();

        // Garbage collection does this some time after a site was deleted
        $db->createCommand()->delete(Table::SITES, ['handle' => 'old'])->execute();

        $this->assertSame(1, $this->entryCount($id));
        $this->assertSame(200, $this->admin()->get("/admin/wheelform/form/edit/$id")->getStatusCode());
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
