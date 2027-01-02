<?php

namespace wheelform\tests;

use Craft;
use craft\elements\Asset;
use wheelform\tests\Support\Client;
use wheelform\tests\Support\TestCase;

class UploadTest extends TestCase
{
    private function uploadForm(array $attributes = []): int
    {
        return $this->createForm([
            self::field('doc', 'file', ['extensions' => 'txt,pdf']),
            self::field('fullname', attributes: ['required' => 1]),
        ], $attributes);
    }

    private function assetId(int $formId): ?int
    {
        foreach ($this->lastEntry($formId)->value as $value) {
            if ($value->field->type === 'file') {
                return json_decode($value->value)->assetId;
            }
        }

        return null;
    }

    public function testServerPathIsNotInTheResponse(): void
    {
        $id = $this->uploadForm();

        $response = (new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]);

        $result = $this->decode($response);
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('note', json_encode($result['entry']));
        $this->assertStringNotContainsString('filePath', (string) $response->getBody());
        $this->assertStringNotContainsString(basename(getcwd()), (string) $response->getBody());
    }

    public function testServerPathIsNotInLastSubmission(): void
    {
        $id = $this->uploadForm();

        $html = (string) (new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']], false)->getBody();

        $this->assertStringContainsString('assetId', html_entity_decode($html));
        $this->assertStringNotContainsString('filePath', $html);
    }

    public function testServerPathIsNotInTheEntriesOfTheForm(): void
    {
        $id = $this->uploadForm();
        (new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]);

        $html = html_entity_decode((string) (new Client())->get('/wf-entries', ['form' => $id, 'entry' => $this->lastEntry($id)->id])->getBody());

        $this->assertSame(2, substr_count($html, '"assetId"'));
        $this->assertSame(2, substr_count($html, 'fullname=Ann'));
        $this->assertStringNotContainsString('filePath', $html);
    }

    public function testSuccessMessageOnlyShowsTheFileName(): void
    {
        $id = $this->uploadForm(['options' => ['submit_message' => 'Thanks [fullname], got [doc].']]);

        $result = $this->decode((new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]));

        $this->assertMatchesRegularExpression('/^Thanks Ann, got note\w*\.txt\.$/', $result['message']);
    }

    public function testEntryPagesWorkAfterTheFileWasDeleted(): void
    {
        $id = $this->uploadForm();
        (new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]);
        $asset = Craft::$app->getAssets()->getAssetById($this->assetId($id));
        $this->assertNotNull($asset);
        Craft::$app->getElements()->deleteElement($asset, true);

        $list = $this->admin()->get("/admin/wheelform/form/$id/entries");
        $this->assertSame(200, $list->getStatusCode());
        $this->assertStringContainsString('file removed', (string) $list->getBody());
        $this->assertSame(200, $this->admin()->get('/admin/wheelform/entry/' . $this->lastEntry($id)->id)->getStatusCode());
    }

    public function testInvalidSubmissionLeavesNoFile(): void
    {
        $id = $this->uploadForm();
        $before = Asset::find()->count();

        $result = $this->decode((new Client())->submit($id, ['fullname' => ''], ['doc' => ['note.txt', 'hello']]));

        $this->assertFalse($result['success']);
        $this->assertSame($before, Asset::find()->count());
    }

    public function testFailedUploadIsAnError(): void
    {
        $id = $this->uploadForm();

        $this->withSettings(['volume_id' => 99999], function() use ($id) {
            $result = $this->decode((new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['note.txt', 'hello']]));
            $this->assertFalse($result['success']);
            $this->assertArrayHasKey('doc', $result['errors']);
        });
        $this->assertSame(0, $this->entryCount($id));
    }

    public function testExtensionIsChecked(): void
    {
        $id = $this->uploadForm();

        $result = $this->decode((new Client())->submit($id, ['fullname' => 'Ann'], ['doc' => ['evil.php', '<?php']]));

        $this->assertArrayHasKey('doc', $result['errors']);
    }

    public function testFileFieldCanBeLeftEmpty(): void
    {
        $id = $this->uploadForm();

        $this->assertTrue($this->decode((new Client())->submit($id, ['fullname' => 'Ann']))['success']);
        $this->assertSame(200, $this->admin()->get("/admin/wheelform/form/$id/entries")->getStatusCode());
    }
}
