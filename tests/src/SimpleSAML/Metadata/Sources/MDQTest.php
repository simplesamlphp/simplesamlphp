<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Metadata\Sources;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Metadata\MetaDataStorageSource;
use SimpleSAML\Metadata\Sources\MDQ;
use SimpleSAML\Utils;

#[CoversClass(MDQ::class)]
final class MDQTest extends TestCase
{
    protected function setUp(): void
    {
        Configuration::loadFromArray([], '[ARRAY]', 'simplesaml');
    }


    protected function tearDown(): void
    {
        Configuration::clearInternalState();
    }


    /**
     * A lookup that misses the cache must download the metadata with Utils\HTTP::fetch().
     */
    public function testUncachedLookupFetchesFromMDQServer(): void
    {
        $entityId = 'https://idp.example.org/idp/shibboleth';

        /** @var \SimpleSAML\Metadata\Sources\MDQ $mdq */
        $mdq = MetaDataStorageSource::getSource(['type' => 'mdq', 'server' => 'https://mdq.example.org']);

        $httpUtils = $this->createMock(Utils\HTTP::class);
        $httpUtils->expects($this->once())
            ->method('fetch')
            ->with('https://mdq.example.org/entities/' . urlencode($entityId))
            ->willReturn(false);
        $mdq->setHttpUtils($httpUtils);

        $this->assertNull($mdq->getMetaData($entityId, 'saml20-idp-remote'));
    }
}
