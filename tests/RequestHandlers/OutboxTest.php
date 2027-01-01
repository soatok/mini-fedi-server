<?php
declare(strict_types=1);
namespace Soatok\MiniFedi\Tests\RequestHandlers;

use FediE2EE\PKD\Crypto\HttpSignature;
use FediE2EE\PKD\Crypto\SecretKey;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Soatok\MiniFedi\Orchestration;
use Soatok\MiniFedi\RequestHandlers\Outbox;
use Soatok\MiniFedi\Tables\Actors;
use Soatok\MiniFedi\Tables\OutboxTable;
use TypeError;

#[CoversClass(Outbox::class)]
class OutboxTest extends TestCase
{
    public function testLocalActorOutboxPost(): void
    {
        $orchestration = new Orchestration();
        $actorsTable = new Actors($orchestration->getDb());
        $router = require MINIFEDI_BASE_DIR . '/config/routes.php';
        $signer = new HttpSignature();

        $orchestration->stash();
        $actor = $orchestration->createActor('phpunit-' . bin2hex(random_bytes(16)));
        $actor->summary = 'A dummy actor created for PHPUnit testing';
        $this->assertTrue($actorsTable->save($actor));
        $this->assertTrue($actor->hasPrimaryKey());

        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();
        $orchestration->createPublicKeyForActor($actor, $pk->toString());

        $uri = 'https://minifedi.localhost/users/' . urlencode($actor->username) . '/outbox';
        $body = json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Follow']);
        $fp = fopen('php://temp', 'w+');
        fwrite($fp, $body);
        fseek($fp, 0);

        // Create signed request
        $request = new ServerRequest([], [], $uri, 'POST', $fp);
        $request = $request->withHeader('Content-Type', 'application/activity+json')
            ->withHeader('Content-Digest', 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':');
        $signed = $signer->sign(
            $sk,
            $request,
            ['@method', '@path', 'host', 'content-type', 'content-digest'],
            'https://minifedi.localhost/users/' . urlencode($actor->username) . '#main-key'
        );

        if (!($signed instanceof ServerRequestInterface)) {
            throw new TypeError('Unexpected return type');
        }
        try {
            $response = $router->dispatch(new ServerRequest([], [], $uri, 'GET'));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($uri, json_decode((string) $response->getBody(), true)['id']);

            $response = $router->dispatch($signed);
            $this->assertSame(202, $response->getStatusCode(), 'Outbox post failed');

            $changed = $signed->withBody(Utils::streamFor('{}'));
            $this->assertSame(400, $router->dispatch($changed)->getStatusCode());
            $invalid = $signed->withHeader('Signature', 'sig1=:AA==:');
            $this->assertSame(400, $router->dispatch($invalid)->getStatusCode());
            $this->assertSame([$body], $orchestration->getDb()->col('SELECT message FROM minifedi_outbox'));
        } finally {
            $orchestration->flushAndUnstash();
        }
    }

    public function testRemoteActorOutboxPost(): void
    {
        $orchestration = new Orchestration();
        $actorsTable = new Actors($orchestration->getDb());
        $handler = new Outbox();
        $signer = new HttpSignature();

        $orchestration->stash();
        $actor = $orchestration->createActor('phpunit-' . bin2hex(random_bytes(16)));
        $actor->summary = 'A dummy actor created for PHPUnit testing';
        $this->assertTrue($actorsTable->save($actor));
        $this->assertTrue($actor->hasPrimaryKey());

        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();

        $uri = 'https://minifedi.localhost/users/' . urlencode($actor->username) . '/outbox';
        $body = json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Follow']);
        $fp = fopen('php://temp', 'w+');
        fwrite($fp, $body);
        fseek($fp, 0);

        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'publicKey' => [
                    'publicKeyPem' => $pk->toString()
                ]
            ]))
        ]);
        $handlerStack = HandlerStack::create($mock);
        OutboxTable::setMockClient(new Client(['handler' => $handlerStack]));

        // Create signed request
        $request = new ServerRequest([], [], $uri, 'POST', $fp);
        $request = $request->withAttribute('username', $actor->username)
            ->withHeader('Content-Type', 'application/activity+json')
            ->withHeader(
                'Content-Digest',
                'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':'
            );
        $signed = $signer->sign(
            $sk,
            $request,
            ['@method', '@path', 'host', 'content-type', 'content-digest'],
            'https://remote.example.com/actor#main-key'
        );

        if (!($signed instanceof ServerRequestInterface)) {
            throw new TypeError('Unexpected return type');
        }
        try {
            $response = $handler->handle($signed);
            $this->assertSame(202, $response->getStatusCode(), 'Outbox post failed');
        } finally {
            OutboxTable::clearMockClient();
            $orchestration->flushAndUnstash();
        }
    }
}
