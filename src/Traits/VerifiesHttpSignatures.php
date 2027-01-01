<?php
declare(strict_types=1);
namespace Soatok\MiniFedi\Traits;

use Exception;
use FediE2EE\PKD\Crypto\{
    HttpSignature,
    PublicKey
};
use Psr\Http\Message\ServerRequestInterface;
use Soatok\MiniFedi\Exceptions\{
    InvalidRequestException,
    ConfigException,
    TableException
};
use Soatok\MiniFedi\TableRecordInterface;
use Soatok\MiniFedi\Tables\Fep521aPublicKeys;
use Soatok\MiniFedi\Tables\Records\ActorRecord;
use GuzzleHttp\Client;
use SodiumException;
use Soatok\MiniFedi\Table;

/**
 * @property Client $http
 * @method self newRecord(?TableRecordInterface $parent = null)
 * @method bool save(TableRecordInterface $record)
 */
trait VerifiesHttpSignatures
{
    protected static ?Client $mockClient = null;

    public static function setMockClient(Client $client): void
    {
        self::$mockClient = $client;
    }

    public static function clearMockClient(): void
    {
        self::$mockClient = null;
    }

    /**
     * @throws ConfigException
     * @throws InvalidRequestException
     * @throws SodiumException
     * @throws TableException
     */
    public function accept(ServerRequestInterface $request, ActorRecord $actor): bool
    {
        if (!$actor->hasPrimaryKey()) {
            throw new InvalidRequestException('Actor has not been saved yet');
        }

        // 1. Get the keyId from the signature header.
        $signatureInput = $request->getHeaderLine('Signature-Input');
        if (!preg_match('/keyid="([^"]+)"/', $signatureInput, $matches)) {
            // If it's not provided, we need to get it from the actor property
            // in the request body.
            $body = (string) $request->getBody();
            if (empty($body)) {
                throw new InvalidRequestException('Empty request body');
            }
            $request->getBody()->rewind();
            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                throw new InvalidRequestException('Invalid JSON');
            }
            if (!is_string($decoded['actor'] ?? null) || $decoded['actor'] === '') {
                throw new InvalidRequestException('No actor property in request body');
            }
            $keyId = $decoded['actor'];
        } else {
            $keyId = $matches[1];
        }

        // 2. Fetch the public key.
        $keyIdUrl = parse_url($keyId);
        if (is_array($keyIdUrl) && !empty($keyIdUrl['host'])) {
            if (hash_equals($keyIdUrl['host'], $request->getUri()->getHost())) {
                // Local actor
                $pkTable = new Fep521aPublicKeys($this->db);
                $publicKey = $pkTable->getPublicKey($actor, $keyId)->toCryptoKey();
            } else {
                $client = self::$mockClient;
                if (is_null($client)) {
                    throw new InvalidRequestException('Remote key lookup is disabled');
                }
                /** @psalm-suppress TaintedSSRF Test-only lookup of the remote key ID supplied by the actor. */
                $response = $client->get($keyId, [
                    'headers' => [
                        'Accept' =>
                            'application/ld+json; profile="https://www.w3.org/ns/activitystreams", application/activity+json'
                    ]
                ]);
                $body = (string) $response->getBody();
                $data = json_decode($body, true);
                if (!is_array($data)) {
                    throw new InvalidRequestException('Invalid JSON in actor profile');
                }
                if (!isset($data['publicKey']['publicKeyPem'])) {
                    throw new InvalidRequestException('Public key not found in actor profile');
                }
                $publicKeyPem = $data['publicKey']['publicKeyPem'];
                $publicKey = PublicKey::fromString($publicKeyPem);
            }
        } else {
            throw new InvalidRequestException('Invalid keyId format');
        }

        // 3. Verify the signature.
        $httpSig = new HttpSignature();
        $required = ['@method', '@path', 'host', 'content-type'];
        try {
            $valid = $httpSig->verifyBody($publicKey, $request, $required);
        } catch (Exception $ex) {
            throw new InvalidRequestException('Invalid HTTP signature', 0, $ex);
        }
        if (!$valid) {
            throw new InvalidRequestException('Invalid HTTP signature');
        }

        // 4. Save to inbox/outbox.
        /** @var Table $this */
        $record = $this->newRecord($actor);
        $record->message = (string) $request->getBody();
        return $this->save($record);
    }
}
