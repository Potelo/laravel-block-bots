<?php

namespace Potelo\LaravelBlockBots\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Potelo\LaravelBlockBots\Contracts\Client;
use Potelo\LaravelBlockBots\Tests\TestCase;

class ClientTest extends TestCase
{
    public function test_failed_increment_is_not_treated_as_a_hit_count()
    {
        $client = new Client(Request::create('/'));
        Redis::shouldReceive('eval')->once()->andReturn(false);

        $this->expectException(\UnexpectedValueException::class);
        $client->countHits();
    }

    public function test_reading_a_missing_counter_returns_one_without_creating_it()
    {
        $client = new Client(Request::create('/'));

        $this->assertSame(1, $client->countHits(false));
        $this->assertSame(0, (int) Redis::exists($client->key));
    }

    public function test_reading_an_existing_counter_preserves_hits_and_expiration()
    {
        $client = new Client(Request::create('/'));
        Redis::setex($client->key, 120, 7);

        $this->assertSame('7', $client->countHits(false));
        $this->assertSame('7', Redis::get($client->key));
        $this->assertEqualsWithDelta(120, Redis::ttl($client->key), 1);
    }

    /** @dataProvider counterCases */
    public function test_invalid_frequency_does_not_create_or_change_the_counter($existing)
    {
        $client = new Client(Request::create('/'));
        if ($existing) {
            Redis::setex($client->key, 120, 7);
        }

        $this->expectException(\InvalidArgumentException::class);
        try {
            $client->countHits(true, 'invalid');
        } finally {
            if ($existing) {
                $this->assertSame('7', Redis::get($client->key));
                $this->assertEqualsWithDelta(120, Redis::ttl($client->key), 1);
            } else {
                $this->assertSame(0, (int) Redis::exists($client->key));
            }
        }
    }

    public function counterCases()
    {
        return [
            'missing' => [false],
            'existing' => [true],
        ];
    }
}
