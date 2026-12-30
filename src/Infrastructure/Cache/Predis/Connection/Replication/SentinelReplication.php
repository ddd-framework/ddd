<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Cache\Predis\Connection\Replication;

use Predis\Command\CommandInterface;
use Predis\CommunicationException;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Parameters;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ErrorInterface;

/**
 * The Predis Sentinel replication with two differences:
 *
 * - The sentinels never get credentials ({@see createSentinelConnection()}). The password of the cache configuration
 *   belongs to the data nodes; a sentinel without a password answers AUTH with an error. Predis 2.0.0 sent it to the
 *   sentinels, Predis 3 still sends a default username.
 * - The wait between two attempts of a command stays fixed ({@see executeCommand()}).
 */
class SentinelReplication extends \Predis\Connection\Replication\SentinelReplication
{
    /**
     * @param mixed $parameters Connection, URI or parameters of a sentinel
     * @return NodeConnectionInterface
     */
    protected function createSentinelConnection($parameters)
    {
        if (is_string($parameters)) {
            $parameters = Parameters::parse($parameters);
        }
        if (is_array($parameters)) {
            // set to null, not left out: the defaults of the client's `parameters` option fill every missing key
            $parameters['username'] = null;
            $parameters['password'] = null;
        }
        return parent::createSentinelConnection($parameters);
    }

    /**
     * Runs a command; when its server fails, asks the sentinels for the current servers and tries again, at most
     * `$retryLimit` times (20) with `$retryWait` milliseconds (1000) in between, so an outage without a new master ends
     * with the exception after about 20 seconds plus the connect timeouts. Predis 3 doubles the wait on every attempt
     * without an upper bound, which keeps a process waiting for hours.
     *
     * @param CommandInterface $command
     * @return mixed
     * @throws CommunicationException|StreamInitException
     */
    public function executeCommand(CommandInterface $command)
    {
        for ($retries = 0; ; ++$retries) {
            try {
                $connection = $this->getConnectionByCommand($command);
                $response = $connection->executeCommand($command);
                if ($response instanceof ErrorInterface && $response->getErrorType() === 'LOADING') {
                    throw new ConnectionException($connection, $response->getMessage());
                }
                return $response;
            } catch (CommunicationException|StreamInitException $exception) {
                // StreamInitException (Predis 3 only): no connection could be opened
                $this->wipeServerList();
                if ($exception instanceof CommunicationException) {
                    $exception->getConnection()->disconnect();
                }
                if ($retries === $this->retryLimit) {
                    throw $exception;
                }
                usleep((int)($this->retryWait * 1000));
            }
        }
    }
}
