<?php
namespace wheelform\controllers;

use Craft;
use craft\helpers\App;
use GuzzleHttp\Exception\GuzzleException;
use wheelform\events\MessageEvent;
use wheelform\events\ResponseEvent;
use wheelform\db\Form;
use wheelform\db\FormField;
use wheelform\db\Message;
use wheelform\db\MessageValue;
use wheelform\Plugin;
use wheelform\helpers\TagHelper;
use wheelform\services\FormService;
use wheelform\services\MessageService;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;
use yii\web\Response as YiiResponse;

class MessageController extends BaseController
{
    /**
     * @var Form
     */
    protected $formModel;

    /**
     * @var boolean
     */
    public array|int|bool $allowAnonymous = true;

    /**
     * @var array
     */
    protected $settings = [];

    /**
     * @var string
     */
    const EVENT_BEFORE_SAVE = "beforeSave";

    /**
     * @var string
     */
    const EVENT_BEFORE_VALIDATE = "beforeValidate";

    /**
     * @var string
     */
    const EVENT_AFTER_VALIDATE = "afterValidate";

    /**
     * @var string
     */
    const EVENT_BEFORE_RESPONSE = "beforeResponse";

    /**
     * @var array
     */
    private $config = [];

    /**
     * @throws \yii\web\HttpException
     * @return Yii\web\Response|null
     */
    public function actionSend()
    {
        $this->requirePostRequest();

        $request = Yii::$app->request;
        $plugin = Plugin::getInstance();
        $this->settings = $plugin->getSettings();

        $form_id = intval($request->post('form_id', "0"));
        if($form_id <= 0){
            throw new HttpException(404);
        }

        $this->formModel = Form::find()->where(['id' => $form_id])->with('fields')->one();

        if(empty($this->formModel)) {
            throw new HttpException(404);
        }

        $configService = Craft::$app->getConfig();
        $customConfig = $configService->getConfigFromFile('wheelform');
        if(! empty($customConfig) && is_array($customConfig)) {
            $this->config = $customConfig;
        }

        $message = new Message();
        $message->form_id = $form_id;

        $errors = [];
        //Array of MessageValues to Link to Message;
        $entryValues = [];

        if($this->formModel->active == 0) {
            $errors['form'] = [Craft::t('wheelform', 'Form is no longer active.')];
        }

        if($this->formModel->recaptcha == 1) {
            $userRes = $request->post('g-recaptcha-response', '');
            $recaptcha_secret = '';
            if (!empty($this->settings->recaptcha_secret)) {
                $recaptcha_secret = App::parseEnv($this->settings->recaptcha_secret);
            }

            if(! is_string($userRes) || $this->validateRecaptcha($userRes, (string)$recaptcha_secret) == false)
            {
                $errors['recaptcha'] = [Craft::t('wheelform', "The reCAPTCHA wasn't entered correctly. Try again.")];
            }
        }

        if(! empty($this->formModel->options['honeypot'])) {
            $honeypotFieldValue = isset($this->formModel->options['honeypot_value']) ? $this->formModel->options['honeypot_value'] : '';
            $userHoneypot = $request->post($this->formModel->options['honeypot'], $honeypotFieldValue);
            if (!empty($userHoneypot) && $userHoneypot !== $honeypotFieldValue) {
                $honeypot_error = Craft::t('wheelform', "Leave honeypot field empty.");
                if (!empty($this->config['honeypotField']['error_message']) && is_string($this->config['honeypotField']['error_message'])) {
                    $honeypot_error = $this->config['honeypotField']['error_message'];
                }
                $errors['honeypot'] = [$honeypot_error];
            }
        }

        $beforeValidateEvent = new MessageEvent([
            'form_id' => $this->formModel->id,
            'message' => $request->post(),
            'errors' => $errors,
        ]);

        //Trigger Event to allow plugins to do custom validation to the values
        $this->trigger(self::EVENT_BEFORE_VALIDATE, $beforeValidateEvent);
        $errors = $beforeValidateEvent->errors;

        $visualFields = FormField::getVisualFields();
        if(empty($errors)) {
            // Get Form Fields to validate them
            foreach ($this->formModel->fields as $field) {
                if(in_array($field->type, $visualFields)) {
                    continue;
                }
                $messageValue = new MessageValue;
                $messageValue->setScenario($field->type);
                $messageValue->field_id = $field->id;
                $messageValue->value = $request->post($field->name, null);

                if($messageValue->validate()) {
                    $entryValues[] = $messageValue;
                } else {
                    $errors[$field->name] = $messageValue->getErrors('value');
                }
            }
        }

        // Files are only stored once every field is valid
        if (empty($errors)) {
            foreach ($entryValues as $messageValue) {
                if (! $messageValue->storeUpload()) {
                    $errors[$messageValue->field->name] = $messageValue->getErrors('value');
                }
            }
        }

        //Trigger Event to allow plugins to do custom validation to the values
        $event = new MessageEvent([
            'form_id' => $this->formModel->id,
            'message' => $entryValues,
            'errors' => $errors,
        ]);
        $this->trigger(self::EVENT_AFTER_VALIDATE, $event);

        $errors = $event->errors;

        if (! empty($errors)) {
            $this->_discardUploads($event->message);
            return $this->_errorResponse($errors);
        }

        //Trigger Event to allow plugins to modify fields before being saved to the database
        $this->trigger(self::EVENT_BEFORE_SAVE, $event);

        // Values for Mailer
        $senderValues = [];
        // Save Form entry to database
        $isSaveForm = boolval($this->formModel->save_entry);

        if($isSaveForm && $event->saveMessage) {
            $message->save();
            // Only save session values on non ajax request to prevent polluting the next request
            if (! $request->isAjax) {
                //$message->id does not exists if user turned off database saving
                Craft::$app->getSession()->setFlash('wheelformLastSubmissionId', $message->id, true);
            }
        }

        if(is_array($event->message)) {
            foreach($event->message as $eventValue) {
                $field = $eventValue->field;
                $senderValues[$field->name] = [
                    'label' => $field->getLabel(),
                    'type' => $field->type,
                    'value' => $eventValue->value,
                ];

                if($isSaveForm && $event->saveMessage) {
                    $message->link('value', $eventValue);
                }
            }
        }

        if($this->formModel->send_email && $event->sendMessage) {
            $mailer = $plugin->getMailer();
            if (! $mailer->send($this->formModel, $senderValues)) {
                if (! $message->id) {
                    // Nobody would ever see this message, the visitor needs to know
                    $this->_discardUploads($event->message);
                    return $this->_errorResponse([
                        'form' => [Craft::t('wheelform', 'Your message could not be sent, please try again later.')],
                    ]);
                }

                // The entry is saved, the email can be sent again from the control panel
                $message->setEmailFailures($mailer->getFailures());
                $message->save(false);
            }
        }

        // Settings are empty until they are saved for the first time
        $success_message = $this->settings->success_message
            ?: Craft::t('wheelform', 'Thank You! we will review your submission shortly.');

        if (! empty($this->formModel->options['submit_message'])) {
            // get submit_message tags
            $tags = TagHelper::getTags([$this->formModel->options['submit_message']]);
            if (!empty($tags)) {
                foreach(array_keys($tags) as $t) {
                    if (array_key_exists($t, $senderValues) && !empty($senderValues[$t]['value'])) {
                        $tags[$t] = $senderValues[$t]['value'];
                        // Only the name, the value has the path of the file on the server
                        if ($senderValues[$t]['type'] === FormField::FILE_SCENARIO) {
                            $tags[$t] = json_decode($senderValues[$t]['value'])->name ?? '';
                        }
                    }
                }
            }
            $success_message = Taghelper::replacePlaseholders($this->formModel->options['submit_message'], $tags);
        }

        // Ajax response
        $responseData = [
            'success' => true,
            'message' => $success_message,
            'errors' => [],
            'data' => [],
            'headers' => [],
            'redirect' => Craft::$app->request->getValidatedBodyParam('redirect'),
            'entry' => [],
        ];

        /**
         * Only create entry values if request is Ajax and the form values are saved
         */
        if($isSaveForm && $request->isAjax) {
            // Yii toArray does not handle nested objects correctly, need to manually create them
            $entry = new MessageService($message->id);
            $responseData['entry'] = $entry->toArray();
            $responseData['entry']['fields'] = [];
            foreach($entry->fields as $f) {
                $responseData['entry']['fields'][] = $f->toArray();
            }
        }

        $responseEvent = new ResponseEvent($responseData);
        $this->trigger(self::EVENT_BEFORE_RESPONSE, $responseEvent);

        if ($request->isAjax) {
            if (! empty($responseEvent->headers) && is_array($responseEvent->headers)) {
                $headers = Yii::$app->response->headers;
                foreach($responseEvent->headers as $k => $v) {
                    $headers->add($k, $v);
                }
            }
            return $this->asJson([
                'success' => $responseEvent->success,
                'message' => $responseEvent->message,
                'data' => $responseEvent->data,
                'errors' => $responseEvent->errors,
                'entry' => $responseEvent->entry,
            ]);
        }

        Craft::$app->getSession()->setNotice($responseEvent->message);
        Craft::$app->getSession()->setFlash('wheelformSuccess',$responseEvent->message);
        Craft::$app->getSession()->setFlash('wheelformSubmittedForm', $this->formModel->id);

        return $this->redirectToEventUrl($responseEvent->redirect, $message);
    }

    /**
     * @param array $errors
     * @return YiiResponse|null
     */
    private function _errorResponse(array $errors): ?YiiResponse
    {
        $request = Yii::$app->request;
        $response = [
            'values' => $request->post(),
            'errors' => $errors,
            'wheelformErrors' => $errors,
            'success' => false,
        ];

        if ($request->isAjax) {
            return $this->asJson($response);
        }

        Craft::$app->getUrlManager()->setRouteParams([
            'variables' => $response,
        ]);
        // Set errors for next session
        (new FormService(['id' => $this->formModel->id]))->setErrors($errors);

        return null;
    }

    /**
     * @param mixed $messageValues
     */
    private function _discardUploads($messageValues): void
    {
        foreach (is_array($messageValues) ? $messageValues : [] as $messageValue) {
            if ($messageValue instanceof MessageValue) {
                $messageValue->discardUpload();
            }
        }
    }

    protected function validateRecaptcha(string $userRes, string $secret)
    {
        $url = "https://www.google.com/recaptcha/api/siteverify";

        if (!empty($this->config['google_recaptcha_url'])) {
            $url = $this->config['google_recaptcha_url'];
        }

        if ($secret === '') {
            Craft::error('Form ' . $this->formModel->id . ' uses reCAPTCHA but the secret key is missing in the plugin settings, all submissions are refused.', __METHOD__);
            return false;
        }

        if ($userRes === '') {
            return false;
        }

        $data = [
            'secret' => $secret,
            'response' => $userRes,
        ];
        // Uses the trusted hosts of the general config
        $ipAddress = Craft::$app->getRequest()->getUserIP();
        if ($ipAddress) {
            $data['remoteip'] = $ipAddress;
        }

        try {
            $response = Craft::createGuzzleClient(['timeout' => 10, 'connect_timeout' => 5])->post($url, ['form_params' => $data]);
            $resp = json_decode((string)$response->getBody());
        } catch (GuzzleException $exception) {
            Craft::error('reCAPTCHA could not be checked: ' . $exception->getMessage(), __METHOD__);
            return false;
        }

        if (empty($resp->success)) {
            Craft::warning('reCAPTCHA refused a submission: ' . implode(', ', (array)($resp->{'error-codes'} ?? ['unknown answer'])), __METHOD__);
            return false;
        }

        if ($this->settings['recaptcha_version'] == '3') {
            return ($resp->score ?? 0) >= (float)$this->settings['recaptcha_min_score'];
        }

        return true;
    }

    /**
     * @param string $url Object containing properties that should be parsed for in the URL.
     * @param mixed $object Object containing properties that should be parsed for in the URL.
     * @param string|null $default The default URL to redirect them to, if no 'redirect' parameter exists. If this is left
     * null, then the current request’s path will be used.
     * @return YiiResponse
     * @throws BadRequestHttpException if the redirect param was tampered with
     */
    protected function redirectToEventUrl(?string $url = null, $object = null, ?string $default = null): YiiResponse
    {
        if ($url === null) {
            if ($default !== null) {
                $url = $default;
            } else {
                $url = Craft::$app->request->getPathInfo();
            }
        } else if ($object) {
            $url = $this->getView()->renderObjectTemplate($url, $object);
        }

        return $this->redirect($url);
    }
}
