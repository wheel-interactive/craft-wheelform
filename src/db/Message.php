<?php
namespace wheelform\db;

use Craft;
use craft\helpers\DateTimeHelper;

//Using Active Record because it extends Models.
/**
 * @property int $id
 * @property int $form_id
 * @property int $read
 * @property string|null $options
 * @property Form $form
 * @property MessageValue[] $value
 * @property \DateTime|string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 */
class Message extends BaseActiveRecord
{

    public static function tableName(): String
    {
        return '{{%wheelform_messages}}';
    }

    /**
     * @inheritdoc
     */
    public function rules(): Array
    {
        return [
            ['form_id', 'required', 'message' => Craft::t('wheelform', 'Form Id cannot be blank.')],
            ['form_id', 'integer', 'message' => Craft::t('wheelform', 'Form Id must be a number.')],
            ['read', 'integer', 'message' => Craft::t('wheelform', '{attribute} must be a number.')],
            [['form_id', 'read'], 'filter', 'filter' => 'intval'],
        ];
    }

    public function getForm()
    {
        return $this->hasOne(Form::class, ['id' => 'form_id']);
    }

    public function getValue()
    {
        return $this->hasMany(MessageValue::class, ['message_id' => 'id']);
    }

    public function getField()
    {
        return $this->hasMany(FormField::class, ['id' => 'field_id'])
            ->via('value');
    }

    /**
     * Emails of this entry that could not be sent
     * @return array<string, string> error by recipient, the recipient is empty if the email could not be created
     */
    public function getEmailFailures(): array
    {
        $options = json_decode((string) $this->options, true);

        return $options['email_failures'] ?? [];
    }

    public function setEmailFailures(array $failures): void
    {
        $options = json_decode((string) $this->options, true) ?: [];
        unset($options['email_failures']);
        if (! empty($failures)) {
            $options['email_failures'] = $failures;
        }

        $this->options = empty($options) ? null : json_encode($options);
    }

    public function getEmailError(): ?string
    {
        $failures = $this->getEmailFailures();
        if (empty($failures)) {
            return null;
        }

        return implode("\n", array_map(
            fn($recipient, $error) => ($recipient === '' ? '' : $recipient . ': ') . $error,
            array_keys($failures),
            $failures
        ));
    }

    /**
     * Saved values in the format the Mailer needs
     */
    public function getMailerValues(): array
    {
        $values = [];
        foreach ($this->getValue()->with('field')->all() as $value) {
            $field = $value->field;
            $values[$field->name] = [
                'label' => $field->getLabel(),
                'type' => $field->type,
                'value' => $field->type === FormField::LIST_SCENARIO ? json_decode((string) $value->value, true) : $value->value,
            ];
        }

        return $values;
    }

    public static function getUnreadCount()
    {
        return self::find()->where(['read' => 0, ])->count();
    }

    public function getValueById(int $valueId)
    {
        return $this->getValue()->where(['field_id' => $valueId])->one();
    }

    public function __get($name)
    {
        if($name == 'dateCreated') {
            return DateTimeHelper::toDateTime($this->getAttribute($name), false);
        }

        return parent::__get($name);
    }
}
