<?php

namespace Tests\Unit;

use App\Libraries\SentryService;
use Exception;
use Sentry;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Tracing\Transaction;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\Support\DatabaseTestCase;

/**
 * @internal
 */
final class SentryServiceTest extends DatabaseTestCase
{
    protected SentryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new SentryService();
    }

    protected function tearDown(): void
    {
        // Return the SDK to its uninitialized state so events never leak between tests
        SentrySdk::init();
        SentrySdk::getGlobalScope()->clear();

        parent::tearDown();
    }

    /**
     * Initializes the SDK with the service's own options and a transport that
     * records events instead of sending them, then marks the service as
     * initialized. The service never initializes itself in the testing environment.
     *
     * @return object{events: list<Event>}
     */
    private function initializeSdk(): object
    {
        $transport = new class () implements TransportInterface {
            /**
             * @var list<Event>
             */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $config                   = config('Sentry');
        $config->dsn              = 'https://public@example.com/1';
        $config->sampleRate       = 1.0;
        $config->tracesSampleRate = 1.0;

        $this->service = new SentryService();

        $options              = $this->getPrivateMethodInvoker($this->service, 'options')();
        $options['transport'] = $transport;
        // Default integrations register global error handlers that outlive the test
        $options['default_integrations'] = false;
        Sentry\init($options);

        $this->setPrivateProperty($this->service, 'initialized', true);
        $this->getPrivateMethodInvoker($this->service, 'configureScope')();

        return $transport;
    }

    public function testOptionsRestrictDataCollection(): void
    {
        $options = $this->getPrivateMethodInvoker($this->service, 'options')();

        $this->assertArrayNotHasKey('send_default_pii', $options);
        $this->assertSame([
            'user_info'           => false,
            'cookies'             => ['mode' => 'off'],
            'http_bodies'         => ['incomingRequest'],
            'gen_ai'              => ['inputs' => false, 'outputs' => false],
            'database_query_data' => false,
            'queues'              => false,
        ], $options['data_collection']);
    }

    public function testSdkAppliesRestrictedDataCollection(): void
    {
        $this->initializeSdk();

        $dataCollection = SentrySdk::getClient()->getOptions()->getDataCollection();

        $this->assertFalse($dataCollection->shouldCollectUserInfo());
        $this->assertSame('off', $dataCollection->getCookies()->getMode());
        $this->assertFalse($dataCollection->shouldCollectDatabaseQueryData());
        $this->assertFalse($dataCollection->shouldCollectQueues());
        $this->assertSame(['inputs' => false, 'outputs' => false], $dataCollection->getGenAi());
    }

    public function testConfigHasNoSendDefaultPiiSetting(): void
    {
        $this->assertFalse(property_exists(config('Sentry'), 'sendDefaultPii'));
    }

    public function testInitializedScopeAddsAppContext(): void
    {
        $transport = $this->initializeSdk();

        $this->service->captureMessage('Test message', 'error');

        $this->assertCount(1, $transport->events);
        $contexts = $transport->events[0]->getContexts();
        $this->assertSame('BMXFeed', $contexts['app']['name']);
        $this->assertArrayHasKey('request', $contexts);
    }

    public function testCaptureExceptionReturnsSentryId(): void
    {
        $transport = $this->initializeSdk();

        $result = $this->service->captureException(new Exception('Test exception'));

        $this->assertCount(1, $transport->events);
        $this->assertSame((string) $transport->events[0]->getId(), $result);
    }

    public function testCaptureExceptionWithContext(): void
    {
        $transport = $this->initializeSdk();

        $result = $this->service->captureException(new Exception('Test exception'), [
            'feed'  => ['id' => 7],
            'stage' => 'fetch',
        ]);

        $this->assertCount(1, $transport->events);
        $this->assertSame((string) $transport->events[0]->getId(), $result);

        $contexts = $transport->events[0]->getContexts();
        $this->assertSame(['id' => 7], $contexts['feed']);
        $this->assertSame(['value' => 'fetch'], $contexts['stage']);
    }

    public function testCaptureExceptionReturnsNullWhenNotInitialized(): void
    {
        // Test behavior when Sentry is not initialized
        $exception = new Exception('Test exception');
        $result    = $this->service->captureException($exception);

        // Should return null when not properly initialized
        $this->assertNull($result);
    }

    public function testCaptureMessage(): void
    {
        $transport = $this->initializeSdk();

        $withoutContext = $this->service->captureMessage('Plain message', 'warning');
        $withContext    = $this->service->captureMessage('Message with context', 'error', ['stage' => 'fetch']);

        $this->assertCount(2, $transport->events);
        $this->assertSame((string) $transport->events[0]->getId(), $withoutContext);
        $this->assertSame((string) $transport->events[1]->getId(), $withContext);
        $this->assertSame('Message with context', $transport->events[1]->getMessage());
        $this->assertSame(['value' => 'fetch'], $transport->events[1]->getContexts()['stage']);
        $this->assertArrayNotHasKey('stage', $transport->events[0]->getContexts());
    }

    public function testCaptureMessageWithDifferentLevels(): void
    {
        // Skip test that requires Sentry configuration
        $this->markTestSkipped('Method requires Sentry DSN and network access');

        // This would test different severity levels (debug, info, warning, error, fatal)
    }

    public function testCaptureMessageReturnsNullWhenNotInitialized(): void
    {
        // Test behavior when Sentry is not initialized
        $result = $this->service->captureMessage('Test message', 'info');

        // Should return null when not properly initialized
        $this->assertNull($result);
    }

    public function testAddBreadcrumb(): void
    {
        $transport = $this->initializeSdk();

        $this->service->addBreadcrumb('Test breadcrumb', 'test', ['key' => 'value']);
        $this->service->captureMessage('Test message', 'error');

        $breadcrumbs = $transport->events[0]->getBreadcrumbs();
        $this->assertCount(1, $breadcrumbs);
        $this->assertSame('Test breadcrumb', $breadcrumbs[0]->getMessage());
        $this->assertSame('test', $breadcrumbs[0]->getCategory());
        $this->assertSame(['key' => 'value'], $breadcrumbs[0]->getMetadata());
    }

    public function testAddBreadcrumbHandlesUninitializedState(): void
    {
        // addBreadcrumb must not throw when Sentry is not initialized
        $this->expectNotToPerformAssertions();

        $this->service->addBreadcrumb('Test breadcrumb', 'test', ['key' => 'value']);
    }

    public function testStartTransaction(): void
    {
        $this->initializeSdk();

        $result = $this->service->startTransaction('test-transaction', 'http.server');

        $this->assertInstanceOf(Transaction::class, $result);
        $this->assertSame('test-transaction', $result->getName());
        $this->assertSame('http.server', $result->getOp());
    }

    public function testStartTransactionReturnsNullWhenNotInitialized(): void
    {
        // Test behavior when Sentry is not initialized
        $result = $this->service->startTransaction('test-transaction', 'http.server');

        // Should return null when not properly initialized
        $this->assertNull($result);
    }

    public function testFlush(): void
    {
        // flush must not throw when Sentry is initialized
        $this->expectNotToPerformAssertions();

        $this->initializeSdk();

        $this->service->flush(2);
    }

    public function testFlushHandlesUninitializedState(): void
    {
        // flush must not throw when Sentry is not initialized
        $this->expectNotToPerformAssertions();

        $this->service->flush(5);
    }

    public function testCaptureExceptionWithInvalidException(): void
    {
        // Test with basic exception
        $exception = new Exception('Test exception');
        $result    = $this->service->captureException($exception);

        // Should handle gracefully and return null when not initialized
        $this->assertNull($result);
    }

    public function testCaptureMessageWithEmptyMessage(): void
    {
        // Test with empty message
        $result = $this->service->captureMessage('', 'info');

        // Should handle gracefully and return null when not initialized
        $this->assertNull($result);
    }

    public function testCaptureMessageWithInvalidLevel(): void
    {
        // Test with invalid severity level
        $result = $this->service->captureMessage('Test message', 'invalid_level');

        // Should handle gracefully and return null when not initialized
        $this->assertNull($result);
    }

    public function testCaptureExceptionWithEmptyContext(): void
    {
        // Test exception capture with empty context array
        $exception = new Exception('Test exception');
        $result    = $this->service->captureException($exception, []);

        $this->assertNull($result);
    }

    public function testCaptureMessageWithEmptyContext(): void
    {
        // Test message capture with empty context array
        $result = $this->service->captureMessage('Test message', 'info', []);

        $this->assertNull($result);
    }

    public function testAddBreadcrumbWithEmptyData(): void
    {
        // An empty data array must not throw
        $this->expectNotToPerformAssertions();

        $this->service->addBreadcrumb('Test breadcrumb', 'test', []);
    }

    public function testStartTransactionWithDefaultOp(): void
    {
        // Test transaction with default operation
        $result = $this->service->startTransaction('test-transaction');

        // Should return null when not initialized
        $this->assertNull($result);
    }

    public function testServiceHandlesNullTimeout(): void
    {
        // A null timeout must not throw
        $this->expectNotToPerformAssertions();

        $this->service->flush(null);
    }
}
