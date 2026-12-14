<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guesty;

use Casamiza\Domain\Webhook\SvixSignatureVerifier;
use Casamiza\Domain\Webhook\WebhookRejection;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Vérification Svix, sur l'exemple publié par Svix lui-même (https://docs.svix.com/receiving/verifying-payloads/how-manual) :
 * il ne dépend donc pas de notre propre calcul de signature.
 */
final class SvixSignatureVerifierTest extends TestCase
{
    private const SECRET = 'whsec_plJ3nmyCDGBKInavdOK15jsl';
    private const ID = 'msg_loFOjxBNrRLzqYUf';
    private const TIMESTAMP = '1731705121';
    private const BODY = '{"event_type":"ping","data":{"success":true}}';
    private const SIGNATURE = 'v1,rAvfW3dJ/X/qxhsaXPOyyCGmRKsaKWcsNccKXlIktD0=';

    private function at(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . (1731705121 + $seconds)));
    }

    public function testTheOfficialSvixExampleIsAccepted(): void
    {
        $result = (new SvixSignatureVerifier())->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(0));

        self::assertNull($result);
    }

    public function testASignatureListIsAcceptedWhenOneV1EntryMatches(): void
    {
        $header = 'v1,' . base64_encode('faux') . ' v2,autre ' . self::SIGNATURE;

        self::assertNull((new SvixSignatureVerifier())->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, $header, $this->at(10)));
    }

    public function testAModifiedBodyIdOrTimestampIsRefused(): void
    {
        $verifier = new SvixSignatureVerifier();

        self::assertSame(WebhookRejection::InvalidSignature, $verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY . ' ', self::SIGNATURE, $this->at(0)));
        self::assertSame(WebhookRejection::InvalidSignature, $verifier->verify(self::SECRET, 'msg_autre', self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(0)));
        self::assertSame(WebhookRejection::InvalidSignature, $verifier->verify(self::SECRET, self::ID, '1731705122', self::BODY, self::SIGNATURE, $this->at(0)));
    }

    public function testAnotherSecretIsRefused(): void
    {
        $result = (new SvixSignatureVerifier())->verify('whsec_' . base64_encode('un-autre-secret'), self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(0));

        self::assertSame(WebhookRejection::InvalidSignature, $result);
    }

    public function testTheTimestampMustBeRecent(): void
    {
        $verifier = new SvixSignatureVerifier();
        $tolerance = SvixSignatureVerifier::TOLERANCE_SECONDS;

        self::assertNull($verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at($tolerance)));
        self::assertNull($verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(-$tolerance)));
        self::assertSame(WebhookRejection::TimestampOutOfRange, $verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at($tolerance + 1)));
        self::assertSame(WebhookRejection::TimestampOutOfRange, $verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(-$tolerance - 1)));
    }

    public function testMissingOrMalformedHeadersAreRefused(): void
    {
        $verifier = new SvixSignatureVerifier();

        self::assertSame(WebhookRejection::MissingHeaders, $verifier->verify(self::SECRET, '', self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(0)));
        self::assertSame(WebhookRejection::MissingHeaders, $verifier->verify(self::SECRET, self::ID, '', self::BODY, self::SIGNATURE, $this->at(0)));
        self::assertSame(WebhookRejection::MissingHeaders, $verifier->verify(self::SECRET, self::ID, 'abc', self::BODY, self::SIGNATURE, $this->at(0)));
        self::assertSame(WebhookRejection::MissingHeaders, $verifier->verify(self::SECRET, self::ID, self::TIMESTAMP, self::BODY, '', $this->at(0)));
    }

    public function testAMalformedSecretNeverAcceptsAnything(): void
    {
        $verifier = new SvixSignatureVerifier();

        foreach (['', 'whsec_', 'whsec_%%%pas-du-base64'] as $secret) {
            self::assertSame(WebhookRejection::InvalidSignature, $verifier->verify($secret, self::ID, self::TIMESTAMP, self::BODY, self::SIGNATURE, $this->at(0)), $secret);
        }
    }
}
