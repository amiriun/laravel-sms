<?php

namespace Amiriun\SMS\Tests;

use Amiriun\SMS\DataContracts\SendSMSDTO;
use Amiriun\SMS\DataContracts\SentSMSOutputDTO;
use Amiriun\SMS\Repositories\StoreSMSDataRepository;
use Amiriun\SMS\Services\Drivers\DriverState;
use Amiriun\SMS\Services\Drivers\FarazSmsDriver;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class FarazSmsDriverTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['sms_test_config'] = [
            'sms' => [
                'farazsms' => [
                    'api_key'       => 'test-api-key',
                    'numbers'       => [
                        '3000505',
                    ],
                    'number_format' => 'english',
                ],
            ],
        ];
    }

    public function testSendPostsSimpleSmsWithApiKeyHeader()
    {
        $dto = $this->makeSendDto();
        $captured = [];

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->willReturnCallback(function ($method, $uri, $options) use (&$captured) {
                $captured = compact('method', 'uri', 'options');

                return $this->successResponse(112233);
            });

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->once())
            ->method('storeSendSMSLog')
            ->with($this->isInstanceOf(SentSMSOutputDTO::class));

        $driver = new FarazSmsDriver($client, $repository);
        $result = $driver->send($dto);

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://api.farazsms.com/ws/v1/sms/simple', $captured['uri']);
        $this->assertSame('test-api-key', $captured['options']['headers']['Api-Key']);
        $this->assertSame('application/json', $captured['options']['headers']['Content-Type']);
        $this->assertSame('application/json', $captured['options']['headers']['Accept']);
        $this->assertSame('Message text', $captured['options']['json']['text']);
        $this->assertSame(['09120000000'], $captured['options']['json']['recipients']);
        $this->assertSame('3000505', $captured['options']['json']['line_number']);
        $this->assertSame('english', $captured['options']['json']['number_format']);
        $this->assertArrayNotHasKey('username', $captured['options']['json']);
        $this->assertArrayNotHasKey('password', $captured['options']['json']);

        $this->assertInstanceOf(SentSMSOutputDTO::class, $result);
        $this->assertSame(112233, $result->messageId);
        $this->assertSame(DriverState::SENT, $result->status);
        $this->assertSame('09120000000', $result->to);
        $this->assertSame('3000505', $result->senderNumber);
        $this->assertSame('farazsms', $result->connectorName);
    }

    public function testSendUsesConfiguredLineNumberWhenSenderIsMissing()
    {
        $dto = $this->makeSendDto();
        $dto->senderNumber = null;
        $captured = [];

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->willReturnCallback(function ($method, $uri, $options) use (&$captured) {
                $captured = $options;

                return $this->successResponse(55);
            });

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->once())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);
        $result = $driver->send($dto);

        $this->assertSame('3000505', $captured['json']['line_number']);
        $this->assertSame('3000505', $result->senderNumber);
    }

    public function testSendInstantPostsPatternSms()
    {
        $dto = $this->makeSendDto();
        $dto->template = 'pattern_code';
        $dto->message = '12345';
        $captured = [];

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->willReturnCallback(function ($method, $uri, $options) use (&$captured) {
                $captured = compact('method', 'uri', 'options');

                return $this->successResponse(9988, 'in-queue');
            });

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->once())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);
        $result = $driver->sendInstant($dto);

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://api.farazsms.com/ws/v1/sms/pattern', $captured['uri']);
        $this->assertSame('test-api-key', $captured['options']['headers']['Api-Key']);
        $this->assertSame('pattern_code', $captured['options']['json']['code']);
        $this->assertSame('09120000000', $captured['options']['json']['recipient']);
        $this->assertSame(['code' => '12345'], $captured['options']['json']['attributes']);
        $this->assertSame('3000505', $captured['options']['json']['line_number']);
        $this->assertSame('english', $captured['options']['json']['number_format']);
        $this->assertSame(9988, $result->messageId);
        $this->assertSame(DriverState::QUEUED, $result->status);
        $this->assertSame('farazsms', $result->connectorName);
    }

    public function testSendThrowsWhenProviderReturnsError()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Problem on Faraz SMS Response: Unauthorized');

        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturn(new Response(401, [], json_encode([
            'status'  => 'error',
            'data'    => null,
            'message' => 'Unauthorized',
        ])));

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->never())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);
        $driver->send($this->makeSendDto());
    }

    /**
     * @dataProvider httpErrorProvider
     */
    public function testSendTurnsHttpErrorIntoPackageException($statusCode, $body, $expectedMessage)
    {
        $client = $this->clientWithMockedResponses([new Response($statusCode, ['Content-Type' => 'application/json'], $body)]);

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->never())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);

        try {
            $driver->send($this->makeSendDto());
            $this->fail('Expected the package exception for HTTP '.$statusCode);
        } catch (ClientException $e) {
            $this->fail('Guzzle ClientException escaped instead of the package exception: '.$e->getMessage());
        } catch (\GuzzleHttp\Exception\ServerException $e) {
            $this->fail('Guzzle ServerException escaped instead of the package exception: '.$e->getMessage());
        } catch (\Exception $e) {
            $this->assertSame('Problem on Faraz SMS Response: '.$expectedMessage, $e->getMessage());
        }
    }

    /**
     * @dataProvider httpErrorProvider
     */
    public function testSendInstantTurnsHttpErrorIntoPackageException($statusCode, $body, $expectedMessage)
    {
        $dto = $this->makeSendDto();
        $dto->template = 'pattern_code';
        $dto->message = '12345';

        $client = $this->clientWithMockedResponses([new Response($statusCode, ['Content-Type' => 'application/json'], $body)]);

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->never())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);

        try {
            $driver->sendInstant($dto);
            $this->fail('Expected the package exception for HTTP '.$statusCode);
        } catch (\GuzzleHttp\Exception\BadResponseException $e) {
            $this->fail('Guzzle exception escaped instead of the package exception: '.$e->getMessage());
        } catch (\Exception $e) {
            $this->assertSame('Problem on Faraz SMS Response: '.$expectedMessage, $e->getMessage());
        }
    }

    public function testSendSucceedsThroughRealGuzzleClientWithMockHandler()
    {
        $client = $this->clientWithMockedResponses([$this->successResponse(4242)]);

        $repository = $this->createMock(StoreSMSDataRepository::class);
        $repository->expects($this->once())->method('storeSendSMSLog');

        $driver = new FarazSmsDriver($client, $repository);
        $result = $driver->send($this->makeSendDto());

        $this->assertSame(4242, $result->messageId);
        $this->assertSame(DriverState::SENT, $result->status);
    }

    public function httpErrorProvider()
    {
        return [
            '401 unauthorized' => [401, json_encode(['status' => 'error', 'data' => null, 'message' => 'Unauthorized']), 'Unauthorized'],
            '422 validation'   => [422, json_encode(['status' => 'error', 'data' => null, 'message' => 'Invalid line number']), 'Invalid line number'],
            '500 server error' => [500, json_encode(['status' => 'error', 'data' => null, 'message' => 'Server error']), 'Server error'],
            '503 non json'     => [503, 'Service Unavailable', 'Unknown error'],
        ];
    }

    /**
     * Real Guzzle client whose transport is replaced by MockHandler, so Guzzle's own
     * http_errors handling applies exactly as it does in production.
     *
     * @param Response[] $responses
     *
     * @return Client
     */
    private function clientWithMockedResponses(array $responses)
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    public function testGetConnectorName()
    {
        $client = $this->createMock(ClientInterface::class);
        $repository = $this->createMock(StoreSMSDataRepository::class);
        $driver = new FarazSmsDriver($client, $repository);

        $this->assertSame('farazsms', $driver->getConnectorName());
        $this->assertSame(DriverState::FAILED, $driver->getSystemStatus('error'));
        $this->assertSame('ارسال شده', $driver->getSystemMessage(DriverState::SENT));
    }

    public function testConfigRegistersFarazSmsGateway()
    {
        $config = include __DIR__.'/../src/config/sms.php';

        $this->assertArrayHasKey('farazsms', $config);
        $this->assertSame('YOUR_API_KEY', $config['farazsms']['api_key']);
        $this->assertArrayHasKey('farazsms', $config['map_gateway_to_connector']);
        $this->assertSame(FarazSmsDriver::class, $config['map_gateway_to_connector']['farazsms']);
        $this->assertArrayNotHasKey('username', $config['farazsms']);
        $this->assertArrayNotHasKey('password', $config['farazsms']);
    }

    /**
     * @return SendSMSDTO
     */
    private function makeSendDto()
    {
        $dto = new SendSMSDTO();
        $dto->setSenderNumber('3000505');
        $dto->setMessage('Message text');
        $dto->setTo('09120000000');

        return $dto;
    }

    /**
     * @param int         $id
     * @param string|null $status
     *
     * @return Response
     */
    private function successResponse($id, $status = 'sent')
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status'  => 'success',
            'data'    => [
                'id'     => $id,
                'type'   => 'simple',
                'status' => $status,
            ],
            'message' => '',
        ]));
    }
}
