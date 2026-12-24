<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Service\SecretRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SecretRedactorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messageProvider(): iterable
    {
        yield 'DSN' => ['Could not connect to mysql://app:s3cret@db:3306/app.', 'Could not connect to mysql://***@db:3306/app.'];
        yield 'DSN, password with @' => ['amqp://app:s3@cret@mq/%2f', 'amqp://***@mq/%2f'];
        yield 'token as user' => ['clone of "https://s3cret@example.com/x.git" failed', 'clone of "https://***@example.com/x.git" failed'];
        yield 'query' => ['GET https://example.com/a?id=5&access_token=s3cret&page=2 returned 403', 'GET https://example.com/a?id=5&access_token=***&page=2 returned 403'];
        yield 'key value' => ['login failed: user=app password=s3cret, host=db', 'login failed: user=app password=***, host=db'];
        yield 'quoted, with spaces' => ["DB_PASSWORD='my s3cret' is invalid", 'DB_PASSWORD=*** is invalid'];
        yield 'JSON' => ['{"api_key": "s3cret", "id": 7}', '{"api_key": ***, "id": 7}'];
        yield 'PHP array' => ["['client_secret' => 's3cret']", "['client_secret' => ***]"];
        yield 'authorization header' => ['Authorization: Basic czNjcmV0', 'Authorization: Basic ***'];
        yield 'bearer' => ['sent Bearer abcdefgh.ijklmnop.qrst', 'sent Bearer ***'];

        // unchanged
        foreach ([
            'The command "app:report" does not exist.',
            'Unexpected token "foo" in line 5',
            'Call to undefined method App\Token::create()',
            "Access denied for user 'app'@'localhost' (using password: YES)",
            'Bearer authentication is required',
            'https://example.com/path?id=5 and mail to ops@example.com',
        ] as $message) {
            yield $message => [$message, $message];
        }
    }

    #[DataProvider('messageProvider')]
    public function testRedact(string $message, string $expected): void
    {
        $this->assertSame($expected, SecretRedactor::redact($message));
    }
}
