<?php namespace Understand\UnderstandLaravel5;

/**
 * Holds the trace of the current request or queued job.
 *
 * A trace id is shared by every service that takes part in the same journey. It
 * travels between services in the W3C `traceparent` header:
 * https://www.w3.org/TR/trace-context/#traceparent-header
 */
class TraceProvider
{

    /**
     * Name of the header that carries the trace between services
     */
    const HEADER = 'traceparent';

    /**
     * Key that carries the trace in queued job payloads
     */
    const QUEUE_PAYLOAD_KEY = 'understand_traceparent';

    /**
     * Returns the current request
     *
     * @var callable|null
     */
    protected $requestResolver;

    /**
     * The request the current trace was started for
     *
     * @var mixed
     */
    protected $request;

    /**
     * @var string
     */
    protected $traceId;

    /**
     * Id of the work done by this service
     *
     * @var string
     */
    protected $spanId;

    /**
     * Id of the work (usually in another service) that triggered this one
     *
     * @var string|null
     */
    protected $parentSpanId;

    /**
     * @var string
     */
    protected $flags = '01';

    /**
     * @param callable|null $requestResolver
     */
    public function __construct($requestResolver = null)
    {
        $this->requestResolver = $requestResolver;
    }

    /**
     * Start a new trace
     *
     * @return void
     */
    public function start()
    {
        $this->request = $this->resolveRequest();
        $this->setTrace($this->generateId(16), null, '01');
    }

    /**
     * Continue the trace of the caller, or start a new one if the value is missing or invalid
     *
     * @param mixed $traceparent
     * @return bool whether an existing trace was continued
     */
    public function continueTrace($traceparent)
    {
        $parsed = $this->parse($traceparent);

        if ( ! $parsed)
        {
            $this->start();

            return false;
        }

        $this->request = $this->resolveRequest();
        $this->setTrace($parsed['trace_id'], $parsed['span_id'], $parsed['flags']);

        return true;
    }

    /**
     * @return string
     */
    public function getTraceId()
    {
        $this->sync();

        return $this->traceId;
    }

    /**
     * @return string
     */
    public function getSpanId()
    {
        $this->sync();

        return $this->spanId;
    }

    /**
     * @return string|null
     */
    public function getParentSpanId()
    {
        $this->sync();

        return $this->parentSpanId;
    }

    /**
     * Header value to send to the next service
     *
     * @return string
     */
    public function getTraceparent()
    {
        $this->sync();

        return implode('-', ['00', $this->traceId, $this->spanId, $this->flags]);
    }

    /**
     * Headers to add to a request sent with any HTTP client
     *
     * @return array
     */
    public function headers()
    {
        return [self::HEADER => $this->getTraceparent()];
    }

    /**
     * Whether the host is in the list. Supports exact names and `*.example.com`
     *
     * @param string $host
     * @param array $allowedHosts
     * @return bool
     */
    public static function hostMatches($host, array $allowedHosts)
    {
        $host = strtolower((string)$host);

        if ($host === '')
        {
            return false;
        }

        foreach ($allowedHosts as $allowed)
        {
            $allowed = strtolower(trim((string)$allowed));

            if ($allowed === $host)
            {
                return true;
            }

            $suffix = substr($allowed, 1);

            if (strpos($allowed, '*.') === 0 && strlen($suffix) > 1 && substr($host, -strlen($suffix)) === $suffix)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the trace when the application starts to handle another request.
     *
     * Comparing the request objects (instead of reading the header once) also covers
     * processes that serve many requests, e.g. Laravel Octane.
     *
     * @return void
     */
    protected function sync()
    {
        $request = $this->resolveRequest();

        if ($this->traceId && $request === $this->request)
        {
            return;
        }

        $this->continueTrace($request ? $request->headers->get(self::HEADER) : null);
    }

    /**
     * @return mixed
     */
    protected function resolveRequest()
    {
        return $this->requestResolver ? call_user_func($this->requestResolver) : null;
    }

    /**
     * @param string $traceId
     * @param string|null $parentSpanId
     * @param string $flags
     * @return void
     */
    protected function setTrace($traceId, $parentSpanId, $flags)
    {
        $this->traceId = $traceId;
        $this->parentSpanId = $parentSpanId;
        $this->spanId = $this->generateId(8);
        $this->flags = $flags;
    }

    /**
     * @param mixed $traceparent
     * @return array|null
     */
    protected function parse($traceparent)
    {
        if ( ! is_string($traceparent))
        {
            return null;
        }

        if ( ! preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/D', trim($traceparent), $matches))
        {
            return null;
        }

        // `ff` is not a valid version and version `00` has exactly 4 parts
        if ($matches[1] === 'ff' || ($matches[1] === '00' && isset($matches[5])))
        {
            return null;
        }

        if (trim($matches[2], '0') === '' || trim($matches[3], '0') === '')
        {
            return null;
        }

        return ['trace_id' => $matches[2], 'span_id' => $matches[3], 'flags' => $matches[4]];
    }

    /**
     * Random lowercase hex id.
     *
     * Ids with 13 or more digits in a row are skipped: Understand.io masks anything
     * that looks like a payment card number. This also rules out the invalid all-zero id.
     *
     * @param int $bytes
     * @return string
     */
    protected function generateId($bytes)
    {
        do
        {
            // random_bytes is not available in PHP 5
            $id = bin2hex(function_exists('random_bytes') ? random_bytes($bytes) : openssl_random_pseudo_bytes($bytes));
        }
        while (preg_match('/\d{13}/', $id));

        return $id;
    }
}
