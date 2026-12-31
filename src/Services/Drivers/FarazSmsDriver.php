<?php

namespace Amiriun\SMS\Services\Drivers;


use Amiriun\SMS\DataContracts\DeliverSMSDTO;
use Amiriun\SMS\DataContracts\SendSMSDTO;
use Amiriun\SMS\DataContracts\SentSMSOutputDTO;
use Amiriun\SMS\Repositories\StoreSMSDataRepository;
use GuzzleHttp\ClientInterface;

class FarazSmsDriver extends AbstractDriver
{
    const BASE_URL = 'https://api.farazsms.com';

    private $client;

    public function __construct(ClientInterface $client, StoreSMSDataRepository $repository)
    {
        $this->client = $client;
        $this->repository = $repository;
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return SentSMSOutputDTO
     * @throws \Exception
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function send(SendSMSDTO $DTO)
    {
        $clientRequest = $this->prepareRequest($DTO);
        $getResponseDTO = $this->prepareResponseDTO($clientRequest, $DTO);
        $this->repository->storeSendSMSLog($getResponseDTO);

        return $getResponseDTO;
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return SentSMSOutputDTO
     * @throws \Exception
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function sendInstant(SendSMSDTO $DTO)
    {
        $clientRequest = $this->prepareInstantRequest($DTO);
        $getResponseDTO = $this->prepareResponseDTO($clientRequest, $DTO);
        $this->repository->storeSendSMSLog($getResponseDTO);

        return $getResponseDTO;
    }

    public function deliver(DeliverSMSDTO $DTO)
    {
        //
    }

    /**
     * @param int|string $statusCode
     *
     * @return string
     */
    public function getSystemStatus($statusCode)
    {
        $statusArray = $this->getStatuseArray();

        if (isset($statusArray[$statusCode])) {
            return $statusArray[$statusCode];
        }

        return DriverState::QUEUED;
    }

    /**
     * @param string $systemStatus
     *
     * @return string
     */
    public function getSystemMessage($systemStatus)
    {
        $messageArray = $this->getStatusMessageArray();

        if (isset($messageArray[$systemStatus])) {
            return $messageArray[$systemStatus];
        }

        return $messageArray[DriverState::FAILED];
    }

    /**
     * @param $res
     * @param SendSMSDTO $DTO
     *
     * @return SentSMSOutputDTO
     * @throws \Exception
     */
    private function prepareResponseDTO($res, SendSMSDTO $DTO)
    {
        $responseObject = json_decode((string)$res->getBody());
        $this->assertSuccessfulResponse($responseObject);

        $providerStatus = $this->extractProviderStatus($responseObject);
        $systemStatus = $this->getSystemStatus($providerStatus);
        $messageResult = $this->extractMessage($responseObject);

        $outputDTO = new SentSMSOutputDTO();
        $outputDTO->status = $systemStatus;
        $outputDTO->messageResult = $messageResult !== '' ? $messageResult : $this->getSystemMessage($systemStatus);
        $outputDTO->messageId = $this->extractMessageId($responseObject);
        $outputDTO->senderNumber = $this->getSenderNumber($DTO->senderNumber);
        $outputDTO->to = $DTO->to;
        $outputDTO->connectorName = $this->getConnectorName();

        return $outputDTO;
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return mixed
     */
    private function getSenderNumber($senderNumber)
    {
        if (is_null($senderNumber)) {
            return config('sms.farazsms.numbers.0');
        }

        return $senderNumber;
    }

    /**
     * @return string
     */
    private function getNumberFormat()
    {
        $numberFormat = config('sms.farazsms.number_format', 'english');

        return $numberFormat ? $numberFormat : 'english';
    }

    /**
     * @return array
     */
    private function getHeaders()
    {
        return [
            'Api-Key'      => config('sms.farazsms.api_key'),
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    private function prepareRequest(SendSMSDTO $DTO)
    {
        $recipients = is_array($DTO->to) ? array_values($DTO->to) : [$DTO->to];

        return $this->client->request(
            'POST',
            self::BASE_URL.'/ws/v1/sms/simple',
            [
                'json'    => [
                    'text'          => $DTO->message,
                    'recipients'    => $recipients,
                    'line_number'   => $this->getSenderNumber($DTO->senderNumber),
                    'number_format' => $this->getNumberFormat(),
                ],
                'headers' => $this->getHeaders(),
                // Let 4xx/5xx responses reach assertSuccessfulResponse() instead of throwing a Guzzle exception.
                'http_errors' => false,
            ]
        );
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    private function prepareInstantRequest(SendSMSDTO $DTO)
    {
        return $this->client->request(
            'POST',
            self::BASE_URL.'/ws/v1/sms/pattern',
            [
                'json'    => [
                    'code'          => $DTO->template,
                    'recipient'     => $DTO->to,
                    'attributes'    => $this->getPatternAttributes($DTO),
                    'line_number'   => $this->getSenderNumber($DTO->senderNumber),
                    'number_format' => $this->getNumberFormat(),
                ],
                'headers' => $this->getHeaders(),
                // Let 4xx/5xx responses reach assertSuccessfulResponse() instead of throwing a Guzzle exception.
                'http_errors' => false,
            ]
        );
    }

    /**
     * @param SendSMSDTO $DTO
     *
     * @return array
     */
    private function getPatternAttributes(SendSMSDTO $DTO)
    {
        if (isset($DTO->attributes) && is_array($DTO->attributes)) {
            return $DTO->attributes;
        }
        if (is_array($DTO->message)) {
            return $DTO->message;
        }
        if (is_object($DTO->message)) {
            return (array)$DTO->message;
        }

        return [
            'code' => $DTO->message,
        ];
    }

    /**
     * @param object|null $responseObject
     *
     * @throws \Exception
     */
    private function assertSuccessfulResponse($responseObject)
    {
        if (!$responseObject || !isset($responseObject->status) || $responseObject->status !== 'success') {
            $message = $this->extractMessage($responseObject);
            if ($message === '') {
                $message = 'Unknown error';
            }

            throw new \Exception('Problem on Faraz SMS Response: '.$message);
        }
    }

    /**
     * @param object|null $responseObject
     *
     * @return mixed
     */
    private function extractMessageId($responseObject)
    {
        if (!$responseObject || !isset($responseObject->data)) {
            return null;
        }
        if (is_object($responseObject->data) && isset($responseObject->data->id)) {
            return $responseObject->data->id;
        }
        if (is_numeric($responseObject->data)) {
            return $responseObject->data;
        }

        return null;
    }

    /**
     * @param object|null $responseObject
     *
     * @return string|null
     */
    private function extractProviderStatus($responseObject)
    {
        if ($responseObject && isset($responseObject->data) && is_object($responseObject->data) && isset($responseObject->data->status)) {
            return $responseObject->data->status;
        }
        if ($responseObject && isset($responseObject->status)) {
            return $responseObject->status;
        }

        return null;
    }

    /**
     * @param object|null $responseObject
     *
     * @return string
     */
    private function extractMessage($responseObject)
    {
        if (!$responseObject) {
            return '';
        }
        if (isset($responseObject->message) && $responseObject->message !== null && $responseObject->message !== '') {
            return $this->stringifyMessage($responseObject->message);
        }
        if (isset($responseObject->messages) && $responseObject->messages !== null && $responseObject->messages !== '') {
            return $this->stringifyMessage($responseObject->messages);
        }

        return '';
    }

    /**
     * @param mixed $message
     *
     * @return string
     */
    private function stringifyMessage($message)
    {
        if (is_string($message) || is_numeric($message)) {
            return (string)$message;
        }

        return json_encode($message);
    }

    /**
     * @return array
     */
    private function getStatuseArray()
    {
        return [
            'success'               => DriverState::SENT,
            'error'                 => DriverState::FAILED,
            'init'                  => DriverState::QUEUED,
            'pending-approval'      => DriverState::QUEUED,
            'in-queue'              => DriverState::QUEUED,
            'not-started'           => DriverState::QUEUED,
            'sent'                  => DriverState::SENT,
            'delivered'             => DriverState::DELIVERED,
            'delivery-failure'      => DriverState::UNDELIVERED,
            'delivery-undetermined' => DriverState::UNDELIVERED,
            'cancelled'             => DriverState::CANCELED,
            'canceled'              => DriverState::CANCELED,
            'rejected'              => DriverState::FAILED,
            'insufficient-balance'  => DriverState::FAILED,
            'send-failure'          => DriverState::FAILED,
            'system-error'          => DriverState::FAILED,
            'blacklist'             => DriverState::BLOCKED,
            'Unauthorized'          => DriverState::AUTH_PROBLEM,
            'unauthorized'          => DriverState::AUTH_PROBLEM,
        ];
    }

    /**
     * @return array
     */
    private function getStatusMessageArray()
    {
        return [
            DriverState::QUEUED       => 'در صف ارسال قرار دارد.',
            DriverState::SENT         => 'ارسال شده',
            DriverState::FAILED       => 'مشکل در ارسال پیامک',
            DriverState::DELIVERED    => 'رسیده به گیرنده',
            DriverState::UNDELIVERED  => 'نرسیده به گیرنده',
            DriverState::CANCELED     => 'ارسال پیام لغو شده است.',
            DriverState::BLOCKED      => 'شماره گیرنده در لیست سیاه قرار دارد.',
            DriverState::AUTH_PROBLEM => 'مشکلی در احراز هویت شما وجود دارد',
        ];
    }
}
