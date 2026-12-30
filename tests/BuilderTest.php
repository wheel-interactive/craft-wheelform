<?php

namespace wheelform\tests;

use Craft;
use wheelform\db\FormField;
use wheelform\tests\Support\TestCase;

class BuilderTest extends TestCase
{
    public function testOptionsAreKeptExactlyAsTyped(): void
    {
        $items = ['0123', '1e5', '1.0', 'Red', ' x '];
        $id = $this->createForm([self::field('size', 'select', ['items' => $items, 'label' => '007'])], ['name' => '2024']);

        $form = $this->loadForm($id);

        $this->assertSame('2024', $form['name']);
        $this->assertSame($items, $form['fields'][0]['options']['items']);
        $this->assertSame('007', $form['fields'][0]['options']['label']);
        $this->assertSame(0, $form['fields'][0]['required']);
    }

    public function testSavingTwiceKeepsOneRowPerField(): void
    {
        $data = self::formData([self::field('first'), self::field('second')]);
        $result = $this->saveForm($data);

        // The builder puts the IDs of the response on its fields
        $this->assertCount(2, $result['fields'] ?? []);
        $data['id'] = $result['form_id'];
        foreach ($result['fields'] as $i => $field) {
            $data['fields'][$i]['id'] = $field['id'];
        }
        $this->saveForm($data);

        $this->assertCount(2, $this->fields($result['form_id']));
    }

    public function testInvalidFieldBlocksTheSave(): void
    {
        $id = $this->createForm([self::field('first')]);
        $data = $this->loadForm($id);
        $data['name'] = 'Changed';
        $data['fields'][] = self::field('');
        $data['fields'][] = self::field('with space');
        $data['fields'][] = self::field('odd', 'unknown');
        $data['fields'][] = self::field('first');

        $result = $this->saveForm($data);

        $this->assertFalse($result['success']);
        $this->assertSame([1, 2, 3, 4], array_keys($result['fieldErrors']));
        $this->assertArrayHasKey('name', $result['fieldErrors'][1]);
        $this->assertArrayHasKey('name', $result['fieldErrors'][2]);
        $this->assertArrayHasKey('type', $result['fieldErrors'][3]);
        $this->assertArrayHasKey('name', $result['fieldErrors'][4]);
        $this->assertSame('Test Form', $this->loadForm($id)['name'], 'Nothing is saved when a field is invalid');
        $this->assertCount(1, $this->fields($id));
    }

    public function testRenamedFieldKeepsItsEntries(): void
    {
        $id = $this->createForm([self::field('color')]);
        $this->admin()->submit($id, ['color' => 'Red']);
        $data = $this->loadForm($id);
        $data['fields'][0]['name'] = 'colour';
        $this->saveForm($data);

        $this->assertSame('Red', $this->lastEntry($id)->value[0]->value);
        $this->assertSame('colour', $this->lastEntry($id)->value[0]->field->name);
    }

    public function testRemovedFieldIsHiddenNotDeleted(): void
    {
        $id = $this->createForm([self::field('keep'), self::field('drop')]);
        $data = $this->loadForm($id);
        unset($data['fields'][1]);
        $this->saveForm($data);

        $this->assertSame(['keep'], array_column($this->loadForm($id)['fields'], 'name'));
        $this->assertCount(2, $this->fields($id));
    }

    public function testFieldsOfOtherFormsAreNotTouched(): void
    {
        $other = $this->createForm([self::field('theirs')]);
        $theirs = $this->fields($other)[0];
        $id = $this->createForm([self::field('mine')]);
        $data = $this->loadForm($id);
        $data['fields'][] = ['id' => $theirs->id] + self::field('stolen');

        $this->assertFalse($this->saveForm($data)['success']);
        $theirs = FormField::findOne($theirs->id);
        $this->assertSame('theirs', $theirs->name);
        $this->assertEquals($other, $theirs->form_id);
    }

    public function testSavingDoesNotWaitForOtherForms(): void
    {
        $other = $this->createForm([self::field('theirs')]);
        $id = $this->createForm([self::field('keep'), self::field('drop')]);
        $data = $this->loadForm($id);
        unset($data['fields'][1]);

        // Someone else is saving the other form
        $transaction = Craft::$app->getDb()->beginTransaction();
        FormField::updateAll(['name' => 'changed'], ['id' => $this->fields($other)[0]->id]);
        try {
            $response = $this->admin()->http->post('/admin/wheelform/form/save', [
                'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $this->admin()->token()],
                'json' => $data,
                'timeout' => 5,
            ]);
        } finally {
            $transaction->rollBack();
        }

        $this->assertTrue($this->decode($response)['success']);
        $this->assertSame(['keep'], array_column($this->loadForm($id)['fields'], 'name'));
    }

    public function testMissingFieldsKeyLeavesFieldsAlone(): void
    {
        $id = $this->createForm([self::field('keep')]);
        $data = self::formData([], ['id' => $id, 'name' => 'Renamed']);
        unset($data['fields']);
        $this->saveForm($data);

        $form = $this->loadForm($id);
        $this->assertSame('Renamed', $form['name']);
        $this->assertCount(1, $form['fields']);
    }

    public function testFormValidation(): void
    {
        $result = $this->saveForm(self::formData([], ['name' => '', 'to_email' => 'nope']));

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('name', $result['errors']);
        $this->assertArrayHasKey('to_email', $result['errors']);
    }

    public function testExportAndImportFields(): void
    {
        $id = $this->createForm([self::field('size', 'select', ['items' => ['01', '1e5']]), self::field('email', 'email')]);
        $target = $this->createForm([]);

        $export = $this->decode($this->admin()->json('/admin/actions/wheelform/form/export-fields', ['params' => ['form_id' => $id]]));
        $json = (string) $this->admin()->get('/admin/actions/wheelform/form/download-file', ['filename' => $export['jsonFile']])->getBody();
        $this->assertCount(2, json_decode($json, true));

        $response = $this->admin()->http->post('/admin/actions/wheelform/form/import-fields', [
            'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $this->admin()->token()],
            'multipart' => [
                ['name' => 'form_id', 'contents' => $target],
                ['name' => 'fields_file', 'filename' => 'fields.json', 'contents' => $json],
            ],
        ]);

        $this->assertSame([], $this->decode($response)['errors']);
        $this->assertSame(['01', '1e5'], $this->loadForm($target)['fields'][0]['options']['items']);
    }
}
