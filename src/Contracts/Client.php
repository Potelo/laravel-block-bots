<?php

namespace Potelo\LaravelBlockBots\Contracts;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use Potelo\LaravelBlockBots\Helpers\IpHelper;
use Potelo\LaravelBlockBots\Jobs\ProcessLogWithIpInfo;

class Client
{
    private const INCREMENT_HITS = <<<'LUA'
local hits = redis.call('INCR', KEYS[1])
if redis.call('TTL', KEYS[1]) == -1 then
    redis.call('EXPIREAT', KEYS[1], ARGV[1])
end
return hits
LUA;

    public $id;
    
    /**
     * The original client IP address.
     * Used for reverse DNS lookups and logging.
     * @var string|null
     */
    public $ip;
    
    /**
     * The trackable IP address (normalized IPv6 prefix or original IPv4).
     * Used for rate limiting, whitelisting, and Redis key generation.
     * @var string|null
     */
    public $trackableIp;
    
    public $userAgent;
    public $key;
    public $logKey;
    public $url;

    /**
     * @var \Potelo\LaravelBlockBots\Contracts\Configuration
     */
    private $options;

    public function __construct($request)
    {
        $this->options = new Configuration();
        
        $originalIp = $request->getClientIp();
        $this->ip = $originalIp;
        
        // Get the trackable IP (normalized prefix for IPv6, original for IPv4)
        $this->trackableIp = IpHelper::getTrackableIp(
            $originalIp,
            $this->options->ipv6_prefix_length ?? 64
        );
        
        // Use trackable IP for rate limiting identification
        $this->id = Auth::check() ? Auth::id() : $this->trackableIp;
        $this->userAgent = $request->header('User-Agent');
        $this->key = "block_bot:hits:{$this->id}";
        $this->logKey = "block_bot:notified:{$this->trackableIp}";
        $this->url = substr($request->fullUrl(), strlen($request->getScheme() . "://"));
    }

    /**
     * Returns the value of the access counter
     *
     * @return int|string
     * @throws \InvalidArgumentException If the increment frequency is unsupported.
     * @throws \UnexpectedValueException If Redis does not return an integer hit count.
     */
    public function countHits($incrementHits = true, $frequency = 'daily')
    {
        if (!$incrementHits) {
            $hits = Redis::get($this->key);
            return $hits === null || $hits === false ? 1 : $hits;
        }

        $timeout = $this->getTimeoutAt($frequency);
        if ($timeout === null) {
            throw new \InvalidArgumentException('Unsupported rate limit frequency: ' . $frequency);
        }

        $hits = Redis::eval(self::INCREMENT_HITS, 1, $this->key, $timeout);
        if (!is_int($hits)) {
            throw new \UnexpectedValueException('Redis did not return an integer hit count.');
        }

        return $hits;
    }

    /**
     * @return void
     */
    public function logDisallowance($limit, $frequency = 'daily')
    {
        if (!Redis::exists($this->logKey)) {
            Redis::set($this->logKey, 1);
            Redis::expireat($this->logKey, $this->getTimeoutAt($frequency));
            ProcessLogWithIpInfo::dispatch($this, "BLOCKED", $this->options, $limit);
        }
    }

    /**
     * @return float|int|string|void
     */
    protected function getTimeoutAt($frequency)
    {
        switch ($frequency) {
            case 'hourly':
                return Carbon::now($this->options->timezone)->addHour(1)->timestamp;
            case 'daily':
                return Carbon::tomorrow($this->options->timezone)->startOfDay()->timestamp;
            case 'weekly':
                return Carbon::now($this->options->timezone)->addWeek()->startOfWeek(Carbon::MONDAY)->timestamp;
            case 'monthly':
                return (new Carbon('first day of next month', $this->options->timezone))->firstOfMonth()->startOfDay()->timestamp;
            case 'annually':
                return (new Carbon('next year', $this->options->timezone))->startOfYear()->firstOfMonth()->startOfDay()->timestamp;
        }
    }
}
