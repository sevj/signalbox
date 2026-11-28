<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A partner call that got an error status: the base of the client, server and redirection failures.
 */
abstract class PartnerResponseFailed extends PartnerCallFailed
{
    private ?ResponseInterface $response = null;

    public function withResponse(ResponseInterface $response): static
    {
        $this->response = $response;

        return $this;
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response ?? throw new \LogicException('No response attached.');
    }
}
