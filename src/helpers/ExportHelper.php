<?php
namespace wheelform\helpers;

use Craft;
use craft\helpers\StringHelper;
use wheelform\db\Message;
use wheelform\db\FormField;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;

/**
* CsvExport
*
* helper class to output an CSV from a CActiveRecord array.
*
* example usage:
*
*     CsvExport::export(
*         People::model()->findAll(), // a CActiveRecord array OR any CModel array
*         array(
*             'idpeople'=>array('number'),      'number' and 'date' are strings used by CFormatter
*             'birthofdate'=>array('date'),
*         )
*     ,true,'registros-hasta--'.date('d-m-Y H-i').".csv");
*
*
* Please refer to CFormatter about column definitions, this class will use CFormatter.
*
* @author    Christian Salazar <christiansalazarh@gmail.com> @bluyell @yiienespanol (twitter)
* @licence Protected under MIT Licence.
* @date 07 october 2012.
*/
class ExportHelper
{

    public function getCsv($where)
    {
        $filename = 'wheelform_'.gmdate('ymd_His').'_'.strtolower(StringHelper::randomString(10)).'.csv';
        $file = Craft::$app->getPath()->getTempPath().'/'.StringHelper::toLowerCase($filename);
        $messageTable = Message::tableName();

        $query = Message::find()
            ->with(['field', 'value'])
            ->where([
                "{$messageTable}.form_id" => $where['form_id']
            ]);

        if(! empty($where['start_date']))
        {
            $query->andWhere([
                '>=', "{$messageTable}.dateCreated", $where['start_date']
            ]);
        }

        if(! empty($where['end_date']))
        {
            $query->andWhere([
                '<=', "{$messageTable}.dateCreated", $where['end_date']
            ]);
        }

        $messages = $query->all();
        $formatter = Craft::$app->getFormatter();
        $fields = [];
        $message_array = [];
        $total_messages = count($messages);

        for ($i = 0; $i < $total_messages; $i++) {
            $message_array[$i] = [
                'id' => $messages[$i]->id,
                'date_created' => $formatter->asDateTime($messages[$i]->dateCreated),
                'fields' => [],
            ];
            foreach ($messages[$i]->value as $v) {
                $field = $v->field;
                $fields[$field->id] = $field;
                $message_array[$i]['fields'][$field->id] = ['value' => $v->value];
            }
        }
        // Same order as the form
        uasort($fields, fn($a, $b) => [(int)$a->order, $a->id] <=> [(int)$b->order, $b->id]);

        $fp = fopen($file, 'w+');
        //Add Headers
        $this->_putRow($fp, array_merge(['id'], array_values(array_map(fn($field) => $field->label, $fields)), ['Date Created']));
        foreach ($message_array as $m) {
            $row = [$m['id']];
            foreach (array_keys($fields) as $id) {
                $value = $m['fields'][$id]['value'] ?? '';
                if ($fields[$id]->type === FormField::FILE_SCENARIO) {
                    $value = json_decode($value)->name ?? '';
                }
                $row[] = $value;
            }
            $row[] = $m['date_created'];
            $this->_putRow($fp, $row);
        }
        fclose($fp);

        return $file;
    }

    public function getFields($where)
    {
        $filename = 'wheelform_fields_'.gmdate('ymd_His').'_'.strtolower(StringHelper::randomString(10)).'.json';
        $file = Craft::$app->getPath()->getTempPath().'/'.StringHelper::toLowerCase($filename);
        $fieldModel = FormField::find()->select(['name', 'type', 'required', 'index_view','order', 'active', 'options'])->where($where)->all();
        $data = Json::encode($fieldModel);

        $fp = fopen($file, 'w+');
        fwrite($fp, $data);
        fclose($fp);

        return $file;
    }

    /**
     * Spreadsheets run cells that start with these characters as formulas, a quote makes them text.
     * Numbers and phone numbers stay as they are.
     */
    private function _putRow($fp, array $row): void
    {
        $row = array_map(function($value) {
            $value = (string)$value;
            $isFormula = preg_match('/^[=+\-@\t\r\n]/', $value) && ! preg_match('/^[+\-]?[\d\s().,\-]+$/', $value);

            return $isFormula ? "'" . $value : $value;
        }, $row);

        fputcsv($fp, $row, ',', '"', '');
    }
}
