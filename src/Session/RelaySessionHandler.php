<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Session;

use Relay\Relay;
use Relay\Exception;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

class RelaySessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    /**
     * The Relay instance.
     *
     * @var Relay
     */
    protected Relay $relay;

    /**
     * The of seconds after which data will be seen as 'garbage' and cleaned up.
     *
     * @var int
     */
    protected int $ttl;

    /**
     * Session id of prefetched data.
     *
     * @var ?string
     */
    protected ?string $sessionId;

    /**
     * Session data of prefetched data.
     *
     * @var ?string
     */
    protected ?string $sessionData;

    /**
     * Whether sessions are locked while a request uses them.
     *
     * @var bool
     */
    protected bool $locking;

    /**
     * Session id of the held lock.
     *
     * @var ?string
     */
    protected ?string $lockedId = null;

    /**
     * Secret identifying the held lock.
     *
     * @var ?string
     */
    protected ?string $lockToken = null;

    /**
     * Creates a new session handler instance.
     *
     * @param  Relay  $relay
     * @param  ?int  $ttl
     * @param  bool  $locking
     * @return void
     */
    public function __construct(Relay $relay, ?int $ttl = null, bool $locking = false)
    {
        $this->relay = $relay;
        $this->ttl = (int) ($ttl ?: ini_get('session.gc_maxlifetime') ?: 1440);
        $this->locking = $locking;
    }

    /**
     * Registers this instance as the current session handler.
     *
     * @return bool
     */
    public function register(): bool
    {
        return session_set_save_handler($this, true);
    }

    /**
     * Ensures Relay is connected.
     *
     * @param  string  $savePath
     * @param  string  $sessionName
     * @return bool
     */
    public function open(string $savePath, string $sessionName): bool
    {
        return $this->relay->isConnected();
    }

    /**
     * Returns session data for the given session id.
     *
     * @param  string  $id
     * @return string|false
     */
    #[\ReturnTypeWillChange]
    public function read(#[\SensitiveParameter] string $id)
    {
        if ($this->locking) {
            $this->sessionId = null;
            $this->sessionData = null;

            try {
                if (! $this->acquireLock($id)) {
                    return false;
                }
            } catch (Exception $exception) {
                return false;
            }
        }

        if (isset($this->sessionId, $this->sessionData) && $this->sessionId === $id) {
            $data = $this->sessionData;

            $this->sessionId = null;
            $this->sessionData = null;

            return $data;
        }

        try {
            $data = $this->relay->get($id);

            return is_string($data) ? $data : '';
        } catch (Exception $exception) {
            return false;
        }
    }

    /**
     * Writes given data to session id.
     *
     * @param  string  $id
     * @param  string  $data
     * @return bool
     */
    public function write(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $data): bool
    {
        try {
            if ($this->locking) {
                return $this->lockedId === $id && $this->relay->eval(
                    "if redis.call('get', KEYS[1]) == ARGV[1] then redis.call('set', KEYS[2], ARGV[2], 'EX', ARGV[3]) return 1 end return 0",
                    [$id . '_LOCK', $id, $this->lockToken, $this->relay->_pack($data), $this->ttl],
                    2
                ) === 1;
            }

            return $this->relay->setex($id, $this->ttl, $data);
        } catch (Exception $exception) {
            return false;
        }
    }

    /**
     * Destroys the session for the given session id.
     *
     * @param  string  $id
     * @return bool
     */
    public function destroy(#[\SensitiveParameter] string $id): bool
    {
        try {
            $deleted = $this->relay->del($id) !== false;

            if ($this->lockedId === $id) {
                $this->releaseLock();
            }

            return $deleted;
        } catch (Exception $exception) {
            return false;
        }
    }

    /**
     * Validates the given session id.
     *
     * @param  string  $id
     * @return bool
     */
    public function validateId(#[\SensitiveParameter] string $id): bool
    {
        try {
            $data = $this->relay->get($id);
        } catch (Exception $exception) {
            return false;
        } finally {
            $this->sessionId = $id;
            $this->sessionData = is_string($data ?? null) ? $data : '';
        }

        return is_string($data);
    }

    /**
     * Creates a new session id.
     *
     * @return string
     */
    public function create_sid(): string
    {
        $id = session_create_id();

        if ($id === false) {
            throw new \RuntimeException('Unable to create a session ID.');
        }

        return $id;
    }

    /**
     * Resets the session lifetime to the TTL, without recreating a session deleted or expired since it was read.
     *
     * @param  string  $id
     * @param  string  $data
     * @return bool
     */
    public function updateTimestamp(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $data): bool
    {
        try {
            $this->relay->expire($id, (int) $this->ttl);
        } catch (Exception $exception) {
            return false;
        }

        return true;
    }

    /**
     * Deletes nothing, since Redis expires sessions on its own.
     *
     * @param  int  $max_lifetime
     * @return int|false
     */
    #[\ReturnTypeWillChange]
    public function gc(int $max_lifetime)
    {
        return 0;
    }

    /**
     * Releases the session lock, if one is held.
     *
     * @return bool
     */
    public function close(): bool
    {
        try {
            $this->releaseLock();
        } catch (Exception $exception) {
            return false;
        }

        return true;
    }

    /**
     * Acquires the lock for the given session id, retrying while another request holds it.
     *
     * @param  string  $id
     * @return bool
     */
    protected function acquireLock(#[\SensitiveParameter] string $id): bool
    {
        if ($this->lockedId === $id) {
            return true;
        }

        $this->releaseLock();

        $retries = (int) ini_get('relay.session.lock_retries') ?: 100;
        $waitTime = (int) ini_get('relay.session.lock_wait_time') ?: 20000;
        $expire = (int) ini_get('relay.session.lock_expire') ?: (int) ini_get('max_execution_time');

        if ($retries < -1) {
            return false;
        }

        $token = bin2hex(random_bytes(16));

        for ($attempt = 0; ; $attempt++) {
            $acquired = $this->relay->set(
                $id . '_LOCK',
                $token,
                $expire > 0 ? ['NX', 'PX' => $expire * 1000] : ['NX']
            );

            if ($acquired === true) {
                $this->lockedId = $id;
                $this->lockToken = $this->relay->_pack($token);

                return true;
            }

            if ($retries !== -1 && $attempt >= $retries) {
                return false;
            }

            usleep(max(0, $waitTime));
        }
    }

    /**
     * Releases the held lock, unless another request has taken it over.
     *
     * @return void
     */
    protected function releaseLock(): void
    {
        if ($this->lockedId === null) {
            return;
        }

        $id = $this->lockedId;
        $token = $this->lockToken;

        $this->lockedId = null;
        $this->lockToken = null;

        $this->relay->eval(
            "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0",
            [$id . '_LOCK', $token],
            1
        );
    }
}
