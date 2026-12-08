<?php

declare(strict_types=1);

namespace Test\SimpleSAML\Auth;

use ParseError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleSAML\Auth\ProcessingChain;
use SimpleSAML\Configuration;
use SimpleSAML\Error;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\core\Auth\Process\AttributeAdd;
use SimpleSAML\Module\core\Auth\Process\AttributeConditionalAdd;
use SimpleSAML\Module\core\Auth\Process\AttributeLimit;
use SimpleSAML\Module\core\Auth\Process\AttributeMap;
use SimpleSAML\Module\core\Auth\Process\PHP;

class ProcessingChainTest extends TestCase
{
    private const array STATE = ['ReturnCall' => [self::class, 'fail'], 'Attributes' => []];

    private const array SYNTAX_ERROR = ['code' => '', '%precondition' => 'return in_array("x", [] true);'];


    private ?LoggingHandlerInterface $originalLogger;


    /**
     */
    protected function setUp(): void
    {
        Configuration::loadFromArray([], '[ARRAY]', 'simplesaml');
        $this->originalLogger = Logger::getLoggingHandler();
        Logger::setLogLevel(Logger::WARNING);
    }


    protected function tearDown(): void
    {
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler($this->originalLogger);
    }


    /**
     * Expect a single log line at this level that mentions priority 54 and every given part.
     */
    private function expectFilterLogged(int $level, string ...$parts): void
    {
        $contains = array_map($this->stringContains(...), ['priority 54', ...$parts]);
        $handler = $this->createMock(LoggingHandlerInterface::class);
        $handler->expects($this->once())->method('log')->with($level, $this->logicalAnd(...$contains));
        Logger::setLoggingHandler($handler);
    }


    /**
     * @param array<string, string> $options
     * @return array<int, array<string, string>>
     */
    private static function phpFilter(array $options): array
    {
        return [54 => ['class' => 'core:PHP'] + $options];
    }


    /**
     * @param array<string, string> $options
     */
    private static function chainWithPhpFilter(array $options): ProcessingChain
    {
        return new ProcessingChain(
            ['entityid' => 'https://idp.example.org', 'authproc' => self::phpFilter($options)],
            ['entityid' => 'https://sp.example.org'],
        );
    }


    public function testProcessStateWrapsExceptions(): void
    {
        $chain = self::chainWithPhpFilter(['code' => 'throw new \RuntimeException("boom");']);
        $state = self::STATE;
        $this->expectFilterLogged(Logger::WARNING, PHP::class);

        $this->expectException(Error\UnserializableException::class);
        $chain->processState($state);
    }


    public function testProcessStateRethrowsSimpleSAMLExceptionsUnwrapped(): void
    {
        $chain = self::chainWithPhpFilter(['code' => 'throw new \SimpleSAML\Error\BadRequest("boom");']);
        $state = self::STATE;
        $this->expectFilterLogged(Logger::WARNING, PHP::class);

        $this->expectException(Error\BadRequest::class);
        $chain->processState($state);
    }


    public function testProcessStateRethrowsPhpErrors(): void
    {
        $chain = self::chainWithPhpFilter(self::SYNTAX_ERROR);
        $state = self::STATE;
        $this->expectFilterLogged(Logger::WARNING, PHP::class);

        $this->expectException(ParseError::class);
        $chain->processState($state);
    }


    public function testResumeProcessingRethrows(): void
    {
        $state = self::STATE + [ProcessingChain::FILTERS_INDEX => []];
        ProcessingChain::createAndInsertFilters($state, self::phpFilter(self::SYNTAX_ERROR));
        $this->expectFilterLogged(Logger::WARNING, PHP::class);

        $this->expectException(ParseError::class);
        ProcessingChain::resumeProcessing($state);
    }


    public function testProcessStatePassiveRethrowsExceptionsUnwrapped(): void
    {
        $chain = self::chainWithPhpFilter(['code' => 'throw new \RuntimeException("boom");']);
        $state = self::STATE;
        $this->expectFilterLogged(Logger::WARNING, PHP::class);

        $this->expectException(RuntimeException::class);
        $chain->processStatePassive($state);
    }


    public function testThrowingFilterIsLoggedWithItsName(): void
    {
        $chain = self::chainWithPhpFilter([
            '%name' => 'Full name from HR',
            'code' => 'throw new \RuntimeException("boom");',
        ]);
        $state = self::STATE;
        $this->expectFilterLogged(Logger::WARNING, PHP::class, '"Full name from HR"');

        $this->expectException(RuntimeException::class);
        $chain->processStatePassive($state);
    }


    public function testFilterFailingToLoadIsRethrown(): void
    {
        $this->expectFilterLogged(Logger::ERR, AttributeConditionalAdd::class, 'failed to load', '"Staff entitlement"');

        $this->expectExceptionMessage("Unknown condition option: 'unknown'");
        new ProcessingChain(
            ['entityid' => 'https://idp.example.org'],
            ['entityid' => 'https://sp.example.org', 'authproc' => [54 => [
                'class' => 'core:AttributeConditionalAdd',
                '%name' => 'Staff entitlement',
                'conditions' => ['unknown' => true],
                'attributes' => ['eduPersonEntitlement' => ['staff']],
            ]]],
        );
    }


    public function testInsertAuthProcs(): void
    {
        $config = [];
        $authProcs = [
            new AttributeAdd($config, []),
            new AttributeMap($config, []),
        ];
        $state = [
            ProcessingChain::FILTERS_INDEX => [
                new AttributeLimit($config, []),
            ],
        ];
        $this->assertCount(1, $state[ProcessingChain::FILTERS_INDEX], 'Unexpected number of filters preinsert');

        ProcessingChain::insertFilters($state, $authProcs);

        $filterInChain = $state[ProcessingChain::FILTERS_INDEX];
        $this->assertCount(3, $filterInChain);
        $this->assertInstanceOf(AttributeAdd::class, $filterInChain[0]);
        $this->assertInstanceOf(AttributeMap::class, $filterInChain[1]);
        $this->assertInstanceOf(AttributeLimit::class, $filterInChain[2]);
    }


    public function testInsertAuthFromConfigs(): void
    {
        $config = [];
        $authProcsConfigs = [
            [
                'class' => 'core:AttributeAdd',
                'source' => ['myidp'],
            ],
        ];
        $state = [
            ProcessingChain::FILTERS_INDEX => [
                new AttributeLimit($config, []),
            ],
        ];
        $this->assertCount(1, $state[ProcessingChain::FILTERS_INDEX], 'Unexpected number of filters preinsert');

        ProcessingChain::createAndInsertFilters($state, $authProcsConfigs);

        $filterInChain = $state[ProcessingChain::FILTERS_INDEX];
        $this->assertCount(2, $filterInChain);
        $this->assertInstanceOf(AttributeAdd::class, $filterInChain[0]);
        $this->assertInstanceOf(AttributeLimit::class, $filterInChain[1]);
    }
}
