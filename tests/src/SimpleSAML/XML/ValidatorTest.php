<?php

declare(strict_types=1);

namespace SimpleSAML\Test\XML;

use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use SimpleSAML\Test\SigningTestCase;
use SimpleSAML\XML\DOMDocumentFactory;
use SimpleSAML\XML\Signer;
use SimpleSAML\XML\Validator;

/**
 * Tests for SimpleSAML\XML\Validator.
 */
#[CoversClass(Validator::class)]
class ValidatorTest extends SigningTestCase
{
    /**
     */
    public function testValidatorMissingSignature(): void
    {
        $doc = DOMDocumentFactory::fromString('<node>value</node>');

        $this->expectException(Exception::class);
        new Validator($doc);
    }


    /**
     */
    public function testGetX509Certificate(): void
    {
        $doc = DOMDocumentFactory::fromString('<node>value</node>');
        /** @var \DOMElement $node */
        $node = $doc->getElementsByTagName('node')->item(0);

        $signer = new Signer([]);
        $signer->loadPrivateKey($this->good_private_key_file, null, true);
        $signer->loadCertificate($this->good_certificate_file, true);
        // Insert Signature into the signed node (enveloped) — required for xmlseclibs 5.x
        $signer->sign($node, $node);

        $validator = new Validator($doc, 'Id');

        $result = str_replace("\r\n", "\n", $validator->getX509Certificate());
        $expected = $this->good_certificate;

        $this->assertEquals($result, $expected);
    }


    /**
     */
    public function testIsNodeValidatedSuccess(): void
    {
        $doc = DOMDocumentFactory::fromString('<node>value</node>');

        /** @var \DOMElement $node */
        $node = $doc->getElementsByTagName('node')->item(0);

        $signer = new Signer([]);
        $signer->loadPrivateKey($this->good_private_key_file, null, true);
        $signer->sign($node, $node);

        $validator = new Validator(
            $doc,
            'Id',
            ['PEM' => $this->good_certificate],
        );

        $this->assertTrue($validator->isNodeValidated($node));
    }


    /**
     */
    public function testIsNodeValidatedFailure(): void
    {
        $doc = DOMDocumentFactory::fromString('<parent><node1>value1</node1><node2>value2</node2></parent>');

        /** @var \DOMElement $node1 */
        $node1 = $doc->getElementsByTagName('node1')->item(0);

        /** @var \DOMElement $node2 */
        $node2 = $doc->getElementsByTagName('node2')->item(0);

        $signer = new Signer([]);
        $signer->loadPrivateKey($this->good_private_key_file, null, true);
        // Sign node1, insert Signature into node1 (enveloped)
        $signer->sign($node1, $node1);

        $validator = new Validator(
            $doc,
            'Id',
            ['PEM' => $this->good_certificate],
        );

        $this->assertFalse($validator->isNodeValidated($node2));
    }
}
