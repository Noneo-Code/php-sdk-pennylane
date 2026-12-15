<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Concerns;

use Noneo\Sdk\Pennylane\Exception\ConnectionException;
use Noneo\Sdk\Pennylane\Exception\PennylaneException;
use Saloon\Enums\PipeOrder;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;
use Saloon\Http\Response;

trait HandlesPennylaneErrors
{
    /**
     * Sans réponse HTTP — DNS, TLS, délai dépassé —, Saloon lève une
     * `FatalRequestException` qui retient le `PendingRequest`, donc l'en-tête
     * `Authorization` ou le `client_secret` d'un appel OAuth. Elle est
     * traduite ici, sans être chaînée, pour que le consommateur ne reçoive que
     * des `PennylaneException`. Les rejeux passant eux aussi par `send()`, une
     * panne pendant un rejeu est traduite de même.
     *
     * `$request` est marquée sensible : une requête OAuth porte le
     * `client_secret`, et cette frame figure dans la trace de l'exception.
     */
    public function send(#[\SensitiveParameter] Request $request, ?MockClient $mockClient = null, ?callable $handleRetry = null): Response
    {
        try {
            return parent::send($request, $mockClient, $handleRetry);
        } catch (FatalRequestException $exception) {
            throw ConnectionException::fromMessage($exception->getMessage());
        }
    }

    /**
     * Équivalent du plugin `AlwaysThrowOnErrors` de Saloon, réécrit ici pour
     * une seule raison : sa closure ne marque pas la `Response` comme sensible,
     * si bien qu'elle affichait le jeton dans les arguments de trace de toute
     * exception levée. La nôtre le fait.
     */
    public function bootHandlesPennylaneErrors(PendingRequest $pendingRequest): void
    {
        $pendingRequest->middleware()->onResponse(
            callable: static fn (#[\SensitiveParameter] Response $response) => $response->throw(),
            name: 'pennylaneThrowOnErrors',
            order: PipeOrder::LAST,
        );
    }

    /**
     * Le seuil est à 300, pas à 400 : les redirections n'étant pas suivies, un
     * 3xx est une réponse que l'appelant n'obtiendra jamais — le taire lui
     * rendrait un corps vide au lieu d'une erreur.
     */
    public function hasRequestFailed(#[\SensitiveParameter] Response $response): ?bool
    {
        return $response->status() >= 300;
    }

    /**
     * `$response` est marquée sensible : elle mène au `PendingRequest` et donc
     * à l'en-tête `Authorization`. Sans l'attribut, cette frame afficherait le
     * jeton dans toute trace conservant ses arguments.
     */
    public function getRequestException(#[\SensitiveParameter] Response $response, ?\Throwable $senderException): ?\Throwable
    {
        return PennylaneException::fromResponse($response);
    }
}
