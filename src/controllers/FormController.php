<?php
namespace wheelform\controllers;

use Craft;
use craft\web\UploadedFile;
use wheelform\Plugin;
use wheelform\controllers\traits\CpPermissionsTrait;
use wheelform\db\Form;
use wheelform\db\FormField;
use wheelform\helpers\ExportHelper;
use wheelform\models\tools\ImportFile;
use yii\base\Exception;
use yii\helpers\Json;
use yii\web\HttpException;

class FormController extends BaseController
{
    use CpPermissionsTrait;

    protected $settings;

    public function init(): void
    {
        $this->settings = Plugin::getInstance()->getSettings();
        if (!$this->settings->validate()) {
            Craft::$app->getSession()->setError(Craft::t('wheelform', 'Plugin settings need to be configured.'));
        }

        parent::init();
    }

    function actionIndex()
    {
        $formModels = Form::find()->orderBy(['dateCreated' => SORT_ASC])->all();
        $forms = [];
        $user = Craft::$app->getUser();

        foreach($formModels as $formModel) {
            // Can user Manage all forms or the specific one?
            if($user->checkPermission('wheelform_manage_all_forms') || $user->checkPermission('wheelform_edit_form_' . $formModel->id)) {
                $forms[] = $formModel;
            }
        }

        return $this->renderTemplate('wheelform/_index.twig', [
            'wheelforms' => $forms,
            'title' => $this->settings->cp_label,
        ]);
    }

    function actionNew()
    {
        $this->requirePermission('wheelform_new_form');

        $form = new Form();
        $fieldTypes = Json::encode($this->getFieldTypes());
         // Render the template
         return $this->renderTemplate('wheelform/_edit-form.twig', [
            'form' => $form,
            'fieldTypes' => $fieldTypes,
            'CPLabel' => $this->settings->cp_label ?? "Wheel Form",
        ]);
    }

    function actionEdit()
    {
        $params = Craft::$app->getUrlManager()->getRouteParams();
        $form = null;

        if (! empty($params['id'])) {
            $form = Form::findOne(intval($params['id']));
        } elseif(! empty($params['form'])) {
            $form = $params['form'];
        }

        if (! $form) {
            throw new HttpException(404);
        }

        $this->requireChangeSettingsPermission($form->id);

        $fieldTypes = Json::encode($this->getFieldTypes());

        // Render the template
        return $this->renderTemplate('wheelform/_edit-form.twig', [
            'form' => $form,
            'fieldTypes' => $fieldTypes,
            'CPLabel' => $this->settings->cp_label ?? "Wheel Form",
        ]);
    }

    public function actionSave()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();

        $data = json_decode($request->getRawBody(), TRUE);
        if (! empty($data['id'])) {
            $form = Form::findOne(intval($data['id']));
            if (empty($form)) {
                throw new Exception(Craft::t('wheelform', 'No form exists with the ID “{id}”.', array('id' => $data['id'])));
            }
            $this->requireChangeSettingsPermission($form->id);
        } else {
            $this->requirePermission('wheelform_new_form');
            $form = new Form();
        }

        $form->name = trim((string) ($data['name'] ?? ''));
        $form->to_email = $data['to_email'] ?? '';
        $form->active = $data['active'] ?? 0;
        $form->send_email = $data['send_email'] ?? 0;
        $form->recaptcha = $data['recaptcha'] ?? 0;
        $form->save_entry = $data['save_entry'] ?? 1;
        $form->options = $data['options'] ?? [];
        $form->site_id = Craft::$app->sites->currentSite->id;

        // Fields are left alone when they are not part of the request
        $hasFields = isset($data['fields']) && is_array($data['fields']);
        $fields = [];
        $fieldErrors = [];
        if ($hasFields) {
            [$fields, $fieldErrors] = $this->populateFields($form, $data['fields']);
        }

        $isValid = $form->validate();
        if (! $isValid || ! empty($fieldErrors)) {
            $errors = $form->getErrors();
            if (! empty($fieldErrors)) {
                $errors['fields'] = [Craft::t('wheelform', 'Some fields have errors. Nothing was saved.')];
            }
            return $this->asJson([
                'success' => false,
                'errors' => $errors,
                'fieldErrors' => (object) $fieldErrors,
            ]);
        }

        $removedIds = [];
        if ($hasFields && ! $form->isNewRecord) {
            $removedIds = array_diff(
                FormField::find()->select('id')->where(['form_id' => $form->id])->column(),
                array_map(fn($field) => $field->id, $fields)
            );
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $form->save(false);

            foreach ($fields as $field) {
                $field->form_id = $form->id;
                $field->save(false);
            }

            if (! empty($removedIds)) {
                // Removed fields are only hidden, their values are still needed by old entries.
                // Updated by ID, a wider condition locks the fields of other forms
                FormField::updateAll(['active' => 0, 'required' => 0, 'index_view' => 0], ['id' => $removedIds]);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $this->asJson([
            'success' => true,
            'message' =>  Craft::t('wheelform', 'Form saved.'),
            'form_id' => $form->id,
            // Same order as the request, new fields need their ID for the next save
            'fields' => array_map(fn($field) => ['id' => $field->id], $fields),
        ]);
    }

    public function actionDelete()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();

        $data = json_decode($request->getRawBody(), TRUE);
        if (empty($data['id'])) {
            throw new Exception(Craft::t('wheelform', 'No form selected.'));
        }

        $form = Form::findOne(intval($data['id']));
        if (empty($form)) {
            throw new Exception(Craft::t('wheelform', 'No form exists with the ID “{id}”.', array('id' => $data['id'])));
        }

        $this->requireChangeSettingsPermission($form->id);

        return $this->asJson(['success' => $form->delete(), 'message' =>  Craft::t('wheelform', 'Form deleted.')]);
    }

    // currently this field only accepts json fields
    public function actionGetSettings()
    {
        $req =  Craft::$app->getRequest();

        if(! $req->getAcceptsJson())
        {
            throw new HttpException(404);
        }

        $formId = $req->get('form_id');
        if(! is_numeric($formId) || empty($formId))
        {
            throw new HttpException(404);
        }

        $this->requireChangeSettingsPermission(intval($formId));

        $form = Form::find()->where(['id' => $formId])->with('fields')->one();
        if (! $form) {
            throw new HttpException(404);
        }

        $data = [
            'id' => $form->id,
            'name' => $form->name,
            'to_email' => $form->to_email,
            'active' => (int) $form->active,
            'send_email' => (int) $form->send_email,
            'recaptcha' => (int) $form->recaptcha,
            'save_entry' => (int) $form->save_entry,
            'options' => (!empty($form->options) ? json_decode($form->options) : NULL),
            'fields' => [],
        ];

        foreach($form->fields as $field) {
            $data['fields'][] = [
                'id' => $field->id,
                'form_id' => $field->form_id,
                'name' => $field->name,
                'type' => $field->type,
                'required' => (int) $field->required,
                'index_view' => (int) $field->index_view,
                'order' => (int) $field->order,
                'active' => (int) $field->active,
                'options' => (!empty($field->options) ? json_decode($field->options) : NULL),
                'fieldComponent' => $field->model->fieldComponent,
            ];
        }

        return $this->asJson($data);
    }

    public function actionExportFields()
    {
        $req = Craft::$app->getRequest();

        if(! $req->getAcceptsJson())
        {
            throw new HttpException(404);
        }
        $params = $req->getRequiredBodyParam('params');
        $form_id = intval($params['form_id'] ?? 0);
        $where = [];

        if(empty($form_id))
        {
            throw new Exception(Craft::t('wheelform', 'Form ID is required.'));
        }

        $this->requireChangeSettingsPermission($form_id);

        try {
            $exportHelper = new ExportHelper();
            $where['form_id'] = $form_id;
            $where['active'] = 1;

            $jsonPath = $exportHelper->getFields($where);
        } catch (\Throwable $e) {
            throw new Exception('Could not create JSON: '.$e->getMessage());
        }

        if (!is_file($jsonPath)) {
            throw new Exception("Could not create JSON: the JSON file doesn't exist.");
        }

        $filename = pathinfo($jsonPath, PATHINFO_BASENAME);
        $this->rememberDownload($filename);

        return $this->asJson([
            'jsonFile' => pathinfo($filename, PATHINFO_FILENAME)
        ]);
    }

    public function actionImportFields()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $req =  Craft::$app->getRequest();
        $form_id = intval($req->post('form_id'));
        if(empty($form_id)) {
            return $this->asJson([
                'success' => false,
                'errors' => [Craft::t('wheelform', 'Form ID is required')],
            ]);
        }

        $this->requireChangeSettingsPermission($form_id);

        $fileModel = new ImportFile();
        $fileModel->jsonFile = UploadedFile::getInstanceByName('fields_file');

        if(! $fileModel->validate()) {
            return $this->asJson([
                'success' => false,
                'errors' => $fileModel->getErrors('jsonFile'),
            ]);
        }
        $temp = $fileModel->getTempPath();
        $jsonFields = file_get_contents($temp);
        $fields = json_decode($jsonFields, true);
        if(empty($jsonFields) || (json_last_error() !== JSON_ERROR_NONE)) {
            return $this->asJson([
                'success' => false,
                'errors' => [Craft::t('wheelform', 'Empty or invalid Json')],
            ]);
        }

        $errors = [];
        if(is_array($fields)) {
            foreach($fields as $f) {
                $fieldModel = new FormField();
                $f['form_id'] = $form_id;
                $fieldModel->setAttributes($f, false);
                if($fieldModel->validate()) {
                    $fieldModel->save();
                } else {
                    $errors = $fieldModel->getErrors();
                }
            }
        }

        return $this->asJson([
            'success' => Craft::t('wheelform', 'Fields Imported'),
            'errors' => $errors,
        ]);
    }

    public function actionDownloadFile()
    {
        $filename = Craft::$app->getRequest()->getRequiredQueryParam('filename');

        return $this->sendDownload($filename.'.json');
    }

    /**
     * Creates or updates the field models of the form, without saving them
     * @param Form $form
     * @param array $rows
     * @return array{0: FormField[], 1: array} models, and errors by position
     */
    protected function populateFields(Form $form, array $rows): array
    {
        $existing = $form->isNewRecord ? [] : FormField::find()->where(['form_id' => $form->id])->indexBy('id')->all();
        $fields = [];
        $errors = [];
        $names = [];

        foreach (array_values($rows) as $i => $row) {
            $id = (int)($row['id'] ?? 0);
            // id and form_id are never taken from the request; PostgreSQL doesn't like set ids
            $attributes = array_intersect_key($row, array_flip([
                'name', 'type', 'required', 'index_view', 'order', 'active', 'options',
            ]));

            if ($id > 0 && ! isset($existing[$id])) {
                $errors[$i]['name'] = [Craft::t('wheelform', 'This field no longer exists, reload the page.')];
                continue;
            }

            $field = $id > 0 ? $existing[$id] : new FormField();
            $field->setAttributes($attributes, false);
            $field->name = trim((string) $field->name);

            if (! $field->validate()) {
                $errors[$i] = $field->getErrors();
            } elseif (isset($names[$field->name])) {
                $errors[$i]['name'] = [Craft::t('wheelform', 'Name is not unique')];
            }

            $names[$field->name] = true;
            $fields[] = $field;
        }

        return [$fields, $errors];
    }
}
