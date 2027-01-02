<?php
namespace wheelform\services;

use wheelform\db\FormField;
use wheelform\db\Message;
use wheelform\db\MessageValue;

class MessageService extends BaseService
{
    protected $id;

    protected $form_id;

    protected $date;

    protected $fields;

    public function __construct($id = null)
    {
        if(! empty($id)) {
            $model = Message::find()->with('value.field')->where(['id' => $id])->one();
            if($model) {
                $this->id = $model->id;
                $this->form_id = $model->form_id;
                $this->date = $model->dateCreated;
                foreach($model->value as $v) {
                    $this->fields[$v->field->name] = (new FieldService([
                        'name' => $v->field->name,
                        'type' => $v->field->type,
                        'options' => $v->field->options,
                        'order' => $v->field->order,
                        'value' => self::getPublicValue($v),
                    ]));
                }
            }
        }

        parent::__construct();

        return $this;
    }

    /**
     * Value without the path of the file on the server
     */
    public static function getPublicValue(MessageValue $messageValue)
    {
        if ($messageValue->field->type !== FormField::FILE_SCENARIO || empty($messageValue->value)) {
            return $messageValue->value;
        }

        // When the upload failed the value is the error message, it's in the logs
        $file = json_decode($messageValue->value, true);
        if (! is_array($file)) {
            return '';
        }
        unset($file['filePath']);

        return json_encode($file);
    }

    //Getters
    public function getId()
    {
        return $this->id;
    }

    public function getFormId()
    {
        return $this->form_id;
    }

    public function getDate()
    {
        return $this->date;
    }

    public function getFields()
    {
        return $this->fields;
    }

    //Setters
    public function setId($id) {
        $this->id = $id;
    }

    public function setDate($date) {
        $this->date = $date;
    }

    public function addField($field) {
        $this->fields[$field->name] = $field;
    }

    /**
     * @inheritdoc
     */
    public function fields()
    {
        return [
            'id',
            'form_id',
            'date',
            // 'fields',
        ];
    }
}
