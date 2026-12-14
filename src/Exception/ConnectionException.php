<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Exception;

/**
 * Aucune réponse HTTP n'a été obtenue : DNS, TLS, délai dépassé, connexion
 * coupée. `status()` vaut `0`, et aucune nouvelle tentative n'a été faite :
 * sans réponse, rien ne dit si Pennylane a traité l'appel.
 *
 * L'exception d'origine n'est volontairement pas chaînée : elle retient la
 * requête, donc l'en-tête `Authorization` ou le `client_secret` d'un appel
 * OAuth. Son message est repris, expurgé : Guzzle y cite l'URL complète, et
 * sa query porte des filtres — de la donnée métier, voire personnelle — et des
 * curseurs. Query, fragment et identifiants d'URL sont retirés.
 */
final class ConnectionException extends PennylaneException
{
    /**
     * @internal factory du SDK — le consommateur reçoit l'exception, il ne la
     *     construit pas
     */
    public static function fromMessage(string $message): self
    {
        // Le `?…` signale au lecteur que l'URL citée a perdu sa query.
        $redacted = (string) preg_replace_callback(
            '~\b(https?://)(?:[^\s/?#@]*@)?([^\s?#]*)(\?[^\s#]*)?(#\S*)?~i',
            static fn (array $match): string => $match[1].$match[2].(isset($match[3]) && '' !== $match[3] ? '?…' : ''),
            $message,
        );

        return new self(self::truncate($redacted, self::MAX_MESSAGE_LENGTH), 0);
    }
}
