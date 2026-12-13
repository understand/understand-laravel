<?php

use Illuminate\Http\Request;
use Understand\UnderstandLaravel5\Handlers\CallbackHandler;
use Understand\UnderstandLaravel5\Logger;
use Understand\UnderstandLaravel5\TraceProvider;

class TraceTest extends Orchestra\Testbench\TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    const SPAN_ID = '00f067aa0ba902b7';
    const TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    /**
     * @var array
     */
    protected $events = [];

    /**
     * Setup service provider
     *
     * @param object $app
     * @return void
     */
    protected function getPackageProviders($app)
    {
        return ['Understand\UnderstandLaravel5\UnderstandLaravel5ServiceProvider'];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('understand-laravel.service_name', 'checkout');
        $app['config']->set('understand-laravel.trace_hosts', ['payments.test', '*.internal.test']);
    }

    protected function captureEvents()
    {
        $this->events = [];

        $this->app['understand.logger'] = new Logger($this->app['understand.fieldProvider'], new CallbackHandler(function($data)
        {
            $this->events[] = json_decode($data, true);
        }));
    }

    protected function receiveRequest($traceparent = null)
    {
        $request = Request::create('/orders', 'POST');

        if ($traceparent !== null)
        {
            $request->headers->set('traceparent', $traceparent);
        }

        $this->app->instance('request', $request);
    }

    public function testContinuesTheTraceOfTheCaller()
    {
        $this->receiveRequest(self::TRACEPARENT);
        $this->captureEvents();

        $this->app['log']->info('order received');
        $this->app['log']->error('payment failed');

        $this->assertCount(2, $this->events);

        foreach ($this->events as $event)
        {
            $this->assertSame(self::TRACE_ID, $event['trace_id']);
            $this->assertSame(self::SPAN_ID, $event['parent_span_id']);
            $this->assertSame('checkout', $event['service_name']);
            $this->assertSame(1, preg_match('/^[0-9a-f]{16}$/', $event['span_id']));
            $this->assertNotSame(self::SPAN_ID, $event['span_id']);
        }

        $this->assertSame($this->events[0]['span_id'], $this->events[1]['span_id']);
    }

    public function testStartsATraceWhenTheCallerSendsNone()
    {
        $this->receiveRequest();
        $this->captureEvents();

        $this->app['log']->info('one');
        $this->app['log']->info('two');

        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $this->events[0]['trace_id']));
        $this->assertSame($this->events[0]['trace_id'], $this->events[1]['trace_id']);
        $this->assertNull($this->events[0]['parent_span_id']);
    }

    public function testRequestsServedByTheSameProcessDoNotShareATrace()
    {
        $trace = $this->app['understand.traceProvider'];

        $this->receiveRequest(self::TRACEPARENT);
        $this->assertSame(self::TRACE_ID, $trace->getTraceId());

        $this->receiveRequest();
        $second = $trace->getTraceId();
        $this->assertNotSame(self::TRACE_ID, $second);

        $this->receiveRequest();
        $this->assertNotSame($second, $trace->getTraceId());
    }

    public function testInvalidHeadersStartANewTrace()
    {
        $invalid = [
            '', 'abc', 123, null, ['a'],
            '00-00000000000000000000000000000000-00f067aa0ba902b7-01',
            '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01',
            'ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-extra',
            '00-<script>alert(1)</script>-00f067aa0ba902b7-01',
        ];

        foreach ($invalid as $value)
        {
            $trace = new TraceProvider();

            $this->assertFalse($trace->continueTrace($value));
            $this->assertSame(1, preg_match('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/', $trace->getTraceparent()));
            $this->assertNull($trace->getParentSpanId());
        }
    }

    public function testGeneratedIdsNeverLookLikeACardNumber()
    {
        for ($i = 0; $i < 20000; $i++)
        {
            $trace = new TraceProvider();

            if (preg_match('/\d{13}/', $trace->getTraceId() . '-' . $trace->getSpanId()))
            {
                $this->fail('Id can be masked as a card number: ' . $trace->getTraceparent());
            }
        }

        $this->assertTrue(true);
    }

    public function testQueuedJobContinuesTheTraceOfTheRequest()
    {
        if ( ! method_exists('Illuminate\Queue\Queue', 'createPayloadUsing'))
        {
            $this->markTestSkipped('Not supported by this Laravel version');
        }

        $this->receiveRequest(self::TRACEPARENT);
        $requestSpan = $this->app['understand.traceProvider']->getSpanId();

        $payload = $this->createQueuePayload();

        // the worker is another process that knows nothing about the request
        $this->receiveRequest();
        $this->captureEvents();
        $this->processJob($payload);
        $this->app['log']->info('from the job');

        $this->assertSame(self::TRACE_ID, $this->events[0]['trace_id']);
        $this->assertSame($requestSpan, $this->events[0]['parent_span_id']);

        // a job queued by an older version of this package
        $this->processJob('{"job":"test"}');
        $this->assertNotSame(self::TRACE_ID, $this->app['understand.traceProvider']->getTraceId());
    }

    public function testHttpClientSendsTheTraceToConfiguredHostsOnly()
    {
        if ( ! method_exists('Illuminate\Http\Client\Factory', 'globalRequestMiddleware'))
        {
            $this->markTestSkipped('Not supported by this Laravel version');
        }

        $this->receiveRequest(self::TRACEPARENT);
        $http = \Illuminate\Support\Facades\Http::fake();

        $http->get('https://payments.test/charge');
        $http->get('https://api.internal.test/stock');
        $http->get('https://api.stripe.com/v1/charges');
        $http->withHeaders(['traceparent' => 'custom'])->get('https://payments.test/charge');

        $sent = $http->recorded()->map(function($pair) { return $pair[0]->header('traceparent'); })->all();
        $expected = $this->app['understand.traceProvider']->getTraceparent();

        $this->assertStringStartsWith('00-' . self::TRACE_ID . '-', $expected);
        $this->assertSame([[$expected], [$expected], [], ['custom']], $sent);
    }

    public function testHostMatching()
    {
        $hosts = ['api.example.com', '*.internal.test', '', '*', '*.'];

        $this->assertTrue(TraceProvider::hostMatches('API.example.com', $hosts));
        $this->assertTrue(TraceProvider::hostMatches('a.b.internal.test', $hosts));
        $this->assertFalse(TraceProvider::hostMatches('internal.test', $hosts));
        $this->assertFalse(TraceProvider::hostMatches('evilinternal.test', $hosts));
        $this->assertFalse(TraceProvider::hostMatches('api.example.com.evil.test', $hosts));
        $this->assertFalse(TraceProvider::hostMatches('', $hosts));
    }

    public function testTraceCanBeDisabled()
    {
        $this->app['config']->set('understand-laravel.trace_enabled', false);
        $this->receiveRequest(self::TRACEPARENT);
        $this->captureEvents();

        $this->app['log']->info('test');

        $this->assertNull($this->events[0]['trace_id']);
        $this->assertNull($this->events[0]['span_id']);
        $this->assertArrayNotHasKey('trace_id', $this->app['understand.jsProvider']->getJsConfig()['context']);
    }

    public function testValuesSetByTheApplicationAreKept()
    {
        $this->captureEvents();

        $this->app['understand.eventLogger']->logEvent('info', ['message' => 'a', 'trace_id' => 'mine', 'service_name' => 'own'], []);

        $this->assertSame('mine', $this->events[0]['trace_id']);
        $this->assertSame('own', $this->events[0]['service_name']);
    }

    public function testCachedViewGivesEveryPageItsOwnTrace()
    {
        $compiled = $this->app['blade.compiler']->compileString('@understandJsConfig');

        $this->receiveRequest(self::TRACEPARENT);
        $first = $this->renderJsContext($compiled);

        $this->receiveRequest();
        $second = $this->renderJsContext($compiled);

        $this->assertSame(self::TRACE_ID, $first['trace_id']);
        $this->assertNotSame(self::TRACE_ID, $second['trace_id']);
        $this->assertSame($this->app['understand.traceProvider']->getSpanId(), $second['parent_span_id']);
    }

    public function testPagesSendTheTraceToConfiguredHostsOnly()
    {
        $this->assertArrayNotHasKey('traceHosts', $this->app['understand.jsProvider']->getJsConfig());

        $this->app['config']->set('understand-laravel.js_trace_hosts', ['shop.test']);

        $this->assertSame(['shop.test'], $this->app['understand.jsProvider']->getJsConfig()['traceHosts']);
    }

    public function testFacadeReturnsHeadersForOtherHttpClients()
    {
        $this->receiveRequest(self::TRACEPARENT);

        $headers = \Understand\UnderstandLaravel5\Facades\UnderstandTrace::headers();

        $this->assertSame(['traceparent'], array_keys($headers));
        $this->assertStringStartsWith('00-' . self::TRACE_ID . '-', $headers['traceparent']);
    }

    protected function renderJsContext($compiled)
    {
        ob_start();
        eval('?>' . $compiled);

        return json_decode(ob_get_clean(), true)['context'];
    }

    protected function createQueuePayload()
    {
        $queue = new \Illuminate\Queue\SyncQueue();
        $queue->setContainer($this->app);
        $method = new ReflectionMethod($queue, 'createPayload');
        $method->setAccessible(true);

        return $method->invoke($queue, 'test', 'default', []);
    }

    protected function processJob($payload)
    {
        $job = new \Illuminate\Queue\Jobs\SyncJob($this->app, $payload, 'sync', 'sync');

        $this->app['events']->dispatch(new \Illuminate\Queue\Events\JobProcessing('sync', $job));
    }
}
