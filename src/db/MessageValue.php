<?php
namespace wheelform\db;

use Craft;
use craft\base\LocalFsInterface;
use craft\helpers\Html;
use craft\helpers\Template;
use craft\helpers\Assets;
use craft\elements\Asset;
use craft\errors\UploadFailedException;
use craft\helpers\FileHelper;
use craft\web\UploadedFile;
use yii\web\BadRequestHttpException;
use yii\base\ErrorException;
use wheelform\Plugin;

//Using Active Record because it extends Models.
/**
 * @property int $id
 * @property int $message_id
 * @property int $field_id
 * @property mixed $value
 * @property FormField $field
 * @property Message $message
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 */
class MessageValue extends BaseActiveRecord
{
    public static function tableName()
    {
        return '{{%wheelform_message_values}}';
    }

    /**
     * @inheritdoc
     */
    public function rules()
    {
        return [
            [['field_id'], 'required', 'message' => Craft::t('wheelform', 'Field ID cannot be blank.')],
            [['message_id', 'field_id'], 'integer', 'message' => Craft::t('wheelform', '{attribute} must be a number.')],
            [['message_id', 'field_id'], 'filter', 'filter' => 'intval'],
            ['value', 'required', 'when' => function($model){
                    return (bool)$model->field->required;
                }, 'message' => $this->field->getLabel().Craft::t('wheelform', ' cannot be blank.')
            ],
            ['value', 'string', 'on' => [
                    FormField::TEXT_SCENARIO,
                    FormField::TEXTAREA_SCENARIO,
                    FormField::HIDDEN_SCENARIO,
                    FormField::TELEPHONE_SCENARIO,
                    FormField::RADIO_SCENARIO,
                    FormField::DATE_SCENARIO,
                    FormField::TIME_SCENARIO,
                    FormField::CONSENT_SCENARIO,
                ],
                'message' => $this->field->getLabel().Craft::t('wheelform', ' must be valid characters.')
            ],
            ['value', 'string', 'on' => [
                FormField::SELECT_SCENARIO,
            ],
            'when' => function($model){
                return !(bool)$model->field->options['multiple'];
            },
            'message' => $this->field->getLabel().Craft::t('wheelform', ' must be valid characters.')
        ],
            ['value', 'email', 'on' => FormField::EMAIL_SCENARIO,
                'message' => $this->field->getLabel().Craft::t('wheelform', ' is not a valid email address.')],
            ['value', 'number', 'on' => FormField::NUMBER_SCENARIO,
                'message' => $this->field->getLabel().Craft::t('wheelform', ' must be a number.')],
            ['value', 'file', 'on' => FormField::FILE_SCENARIO,
                'skipOnEmpty' => !(bool) $this->field->required,
                'extensions' => (empty($this->field->options['extensions']) ? null : $this->field->options['extensions'])],
            ['value', function($attribute, $params, $validator){
                    if(! is_array($this->$attribute)) {
                        $this->addError($attribute, $this->field->getLabel().Craft::t('wheelform', ' must be an array.'));
                    }
                }, 'on' => FormField::LIST_SCENARIO
            ],
            ['value', 'each', 'rule' => ['string'], 'on' => [
                    FormField::CHECKBOX_SCENARIO,
                    FormField::LIST_SCENARIO,
                ]
            ],
            ['value', 'each', 'rule' => ['string'], 'on' => [
                    FormField::SELECT_SCENARIO,
                ],
                'when' => function($model) {
                    return (bool)$model->field->options['multiple'];
                }
            ],
            ['value', 'in', 'range' => function(){
                    return (empty($this->field->options['items']) ? [] : $this->field->options['items']);
                }, 'when' => function($model){
                    return (isset($model->field->options['validate']) && boolval($model->field->options['validate']) );
                },
                "allowArray" => true,
                'message' => $this->field->getLabel().Craft::t('wheelform', ' has invalid options.')
            ],
        ];
    }

    public function getMessage()
    {
        return $this->hasOne(Message::class, ['id' => 'message_id']);
    }

    public function getField()
    {
        return $this->hasOne(FormField::class, ['id' => 'field_id']);
    }

    public function getValue()
    {
        if($this->field->type == FormField::FILE_SCENARIO) {
            $file = json_decode($this->value);
            if(! empty($file->assetId)) {
                $asset = Craft::$app->getAssets()->getAssetById($file->assetId);
                if (! $asset) {
                    return Craft::t('wheelform', '{name} (file removed)', ['name' => $file->name ?? '']);
                }
                $title = Html::encode($asset->title);
                $url = $asset->getUrl();
                if($url) {
                    $anchor = '<a href="' . $url . '" target="_blank">' . $title . '</a>';
                    return Template::raw($anchor);
                }
                return $title;
            }

            return isset($file->name) ? $file->name : '';
        } elseif($this->field->type == FormField::LIST_SCENARIO) {
            return json_decode($this->value);
        } else {
            return empty($this->value) ? '' : $this->value;
        }
    }

    public function beforeValidate()
    {
        if($this->field->type == FormField::FILE_SCENARIO) {
            $this->value = UploadedFile::getInstanceByName($this->field->name);
        }

        return parent::beforeValidate();
    }

    /**
     * Stores the uploaded file. Call it once the whole submission is valid.
     * @return bool false if the file could not be stored, the error is added to the value
     */
    public function storeUpload(): bool
    {
        if (! $this->value instanceof UploadedFile) {
            return true;
        }

        try {
            $this->value = $this->uploadFile();
        } catch (\Throwable $exception) {
            Craft::error('An error occurred when saving an asset: ' . $exception->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($exception);
            $this->addError('value', $this->field->getLabel().Craft::t('wheelform', ' could not be uploaded, please try again.'));
            return false;
        }

        return true;
    }

    /**
     * Deletes the stored file of a submission that was not accepted
     */
    public function discardUpload(): void
    {
        if ($this->field->type != FormField::FILE_SCENARIO || ! is_string($this->value)) {
            return;
        }

        $file = json_decode($this->value);
        if (! empty($file->assetId)) {
            Craft::$app->getElements()->deleteElementById($file->assetId, Asset::class, null, true);
        }
    }

    public function beforeSave($insert)
    {
        if (! $this->storeUpload()) {
            return false;
        }

        if($this->field->type == FormField::CHECKBOX_SCENARIO && ! empty($this->value)) {
            $this->value = implode(', ', $this->value);
        } elseif ($this->field->type == FormField::SELECT_SCENARIO && (bool)$this->field->options['multiple']) {
            if (is_array($this->value)) {
                $this->value = implode(', ', $this->value);
            }
        } elseif (!empty($this->value) && $this->field->type == FormField::LIST_SCENARIO) {
            $this->value = json_encode($this->value);
        }

        return parent::beforesave($insert);
    }

    /**
     * @return string JSON with the name, asset and server path of the stored file
     */
    protected function uploadFile(): string
    {
        $folder_id = Plugin::getInstance()->getSettings()->volume_id;
        $filename = $this->value->name;
        $tempPath = $this->_getUploadedFileTempPath($this->value);
        $filePath = NULL;
        $assetId = NULL;
        $assetUrl = NULL;

        // folder to upload files has been selected
        if (! empty($folder_id) && is_numeric($folder_id)) {
            // Save file in the folder / Volume selected
            $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($folder_id);
            if (!$folder) {
                throw new BadRequestHttpException('The target folder provided for uploading is not valid');
            }
            $tempName = $this->value->baseName . '_'. uniqid() .'.' . $this->value->extension;

            $asset = new Asset();
            $asset->setScenario(Asset::SCENARIO_CREATE);
            $asset->tempFilePath = $tempPath;
            $asset->filename = Assets::prepareAssetName($tempName);
            $asset->newFolderId = $folder->id;
            $asset->volumeId = $folder->volumeId;
            $asset->avoidFilenameConflicts = true;
            if (! Craft::$app->getElements()->saveElement($asset)) {
                throw new UploadFailedException(0, implode(' ', $asset->getFirstErrors()));
            }

            $fileSystem = $asset->getVolume()->getFs();
            $filename = $asset->filename;
            $assetId = $asset->id;
            $assetUrl = $asset->getUrl();
            // Local volume storage
            if ($fileSystem instanceof LocalFsInterface) {
                $filePath = FileHelper::normalizePath($fileSystem->getRootPath() . DIRECTORY_SEPARATOR . $asset->getVolume()->getSubpath() . $asset->getPath());
            }
        } else {
            // No folder to save the file was selected, use the temp_folder path to attach the file to email
            $filePath = $tempPath;
        }

        return json_encode([
            'name' => $filename,
            'filePath' => $filePath,
            'assetId' => $assetId,
            'assetUrl' => $assetUrl,
        ]);
    }

    protected function _getUploadedFileTempPath(UploadedFile $uploadedFile)
    {
        if ($uploadedFile->getHasError()) {
            throw new UploadFailedException($uploadedFile->error);
        }
        // Move the uploaded file to the temp folder
        try {
            $tempPath = $uploadedFile->saveAsTempFile();
        } catch (ErrorException $e) {
            throw new UploadFailedException(0);
        }
        if ($tempPath === false) {
            throw new UploadFailedException(UPLOAD_ERR_CANT_WRITE);
        }
        return $tempPath;
    }
}
