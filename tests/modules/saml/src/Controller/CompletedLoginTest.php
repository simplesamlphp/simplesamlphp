<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\saml\Controller;

use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\Assertion;
use SAML2\Constants;
use SAML2\Response;
use SAML2\XML\saml\Issuer;
use SAML2\XML\saml\NameID;
use SAML2\XML\saml\SubjectConfirmation;
use SAML2\XML\saml\SubjectConfirmationData;
use SimpleSAML\Configuration;
use SimpleSAML\Error;
use SimpleSAML\Module\saml\Controller\ServiceProvider;
use SimpleSAML\Session;
use SimpleSAML\TestUtils\ClearStateTestCase;
use SimpleSAML\Utils\HTTP;
use SimpleSAML\XMLSecurity\TestUtils\PEMCertificatesMock;

#[CoversClass(ServiceProvider::class)]
class CompletedLoginTest extends ClearStateTestCase
{
    private const string SP = 'https://sp.example.org/simplesaml/';

    private const string IDP = 'https://idp.example.org/';

    private const string REQUEST_ID = '_completed';

    private const string COMPLETED_PAGE = self::SP . 'module.php/saml/sp/login-completed/test-sp';


    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'sp.example.org';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_PORT'] = '443';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/simplesaml/module.php/saml/sp/saml2-acs.php/test-sp';
        $_SERVER['QUERY_STRING'] = '';
        $metadata = vfsStream::setup('metadata', null, [
            'saml20-idp-remote.php' => sprintf(
                '<?php $metadata[%s] = ["certData" => %s];',
                var_export(self::IDP, true),
                var_export(PEMCertificatesMock::getPlainCertificateContents(), true),
            ),
        ]);
        $config = Configuration::loadFromArray([
            'baseurlpath' => self::SP,
            'metadatadir' => $metadata->url(),
            'module.enable' => ['saml' => true],
            'trusted.url.domains' => ['app.example.org'],
        ], '[ARRAY]', 'simplesaml');
        Configuration::setPreLoadedConfig($config, 'config.php');
    }


    /**
     * Submit a fresh, signed response for the request the first login completed.
     *
     * @return string The response ID.
     */
    private function postResponse(): string
    {
        $issuer = new Issuer();
        $issuer->setValue(self::IDP);
        $user = new NameID();
        $user->setValue('test-user');
        $recipient = (new HTTP())->getSelfURLNoQuery();
        $data = new SubjectConfirmationData();
        $data->setInResponseTo(self::REQUEST_ID);
        $data->setRecipient($recipient);
        $data->setNotOnOrAfter(time() + 120);
        $confirmation = new SubjectConfirmation();
        $confirmation->setMethod(Constants::CM_BEARER);
        $confirmation->setSubjectConfirmationData($data);
        $assertion = new Assertion();
        $assertion->setIssuer($issuer);
        $assertion->setNameId($user);
        $assertion->setValidAudiences([self::SP]);
        $assertion->setSubjectConfirmation([$confirmation]);

        $response = new Response();
        $response->setIssuer($issuer);
        $response->setDestination($recipient);
        $response->setInResponseTo(self::REQUEST_ID);
        $response->setAssertions([$assertion]);
        $key = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
        $key->passphrase = PEMCertificatesMock::PASSPHRASE;
        $key->loadKey(PEMCertificatesMock::getPlainPrivateKey());
        $response->setSignatureKey($key);
        $xml = $response->toSignedXML();
        $_POST = [
            'SAMLResponse' => base64_encode($xml->ownerDocument->saveXML($xml)),
            'RelayState' => self::SP . 'another-page',
        ];
        return $response->getId();
    }


    /**
     * Use the previous login as the only source of session data.
     *
     * @param array $previous The record saved by the first login.
     * @param bool $valid Whether the SP session is still authenticated.
     * @param string|null $landing The SP's configured landing page.
     * @param bool $allowUnsolicited Whether the SP permits IdP-initiated login.
     * @return \SimpleSAML\Module\saml\Controller\ServiceProvider
     */
    private function controller(
        array $previous,
        bool $valid = true,
        ?string $landing = null,
        bool $allowUnsolicited = true,
    ): ServiceProvider {
        $authsource = ['saml:SP', 'entityID' => self::SP, 'enable_unsolicited' => $allowUnsolicited];
        if ($landing !== null) {
            $authsource['RelayState'] = $landing;
        }
        Configuration::setPreLoadedConfig(Configuration::loadFromArray(['test-sp' => $authsource]), 'authsources.php');
        $session = $this->createMock(Session::class);
        $session->method('getAuthData')->with('test-sp', 'saml:sp:prevAuth')->willReturn($previous);
        $session->method('isValid')->with('test-sp')->willReturn($valid);
        $session->expects(self::never())->method('doLogin');
        return new ServiceProvider(Configuration::getInstance(), $session);
    }


    /**
     * @return array
     */
    public static function returnDestinations(): array
    {
        $application = 'https://app.example.org/simplesaml/module.php/core/postredirect?view=receipt';
        $otherPort = 'https://sp.example.org:8443/simplesaml/module.php/core/postredirect?view=receipt';
        $query = self::SP . 'account?next=module.php/core/postredirect';
        $postRedirect = self::SP . 'module.php/core/postredirect?RedirId=used';

        return [
            'original GET' => [self::SP . 'account', self::SP . 'home', self::SP . 'account'],
            'same path on another host' => [$application, null, $application],
            'same path on another port' => [$otherPort, null, $otherPort],
            'endpoint name in query' => [$query, null, $query],
            'form POST' => [$postRedirect, self::SP . 'home', self::SP . 'home'],
            'HTTPS to HTTP form' => [
                'http://sp.example.org/simplesaml/module.php/core/postredirect?RedirInfo=used',
                null,
                self::COMPLETED_PAGE,
            ],
            'relative form URL' => [
                '/simplesaml/module.php/core/postredirect?RedirId=used',
                null,
                self::COMPLETED_PAGE,
            ],
            'form URL configured as landing page' => [null, $postRedirect, self::COMPLETED_PAGE],
            'relative landing page' => [null, '/home', 'https://sp.example.org/home'],
            'callback without a return URL' => [null, null, self::COMPLETED_PAGE],
            'empty return and landing URLs' => ['', '', self::COMPLETED_PAGE],
        ];
    }


    #[DataProvider('returnDestinations')]
    public function testFreshResponseForCompletedRequest(?string $returnTo, ?string $landing, string $expected): void
    {
        $this->postResponse();
        $previous = ['id' => '_first-response', 'issuer' => self::IDP, 'inResponseTo' => self::REQUEST_ID];
        if ($returnTo !== null) {
            $previous['redirect'] = $returnTo;
        }
        $controller = $this->controller($previous, landing: $landing, allowUnsolicited: false);
        $result = $controller->assertionConsumerService('test-sp');
        self::assertSame('redirectTrustedURL', $result->getCallable()[1]);
        self::assertSame([$expected], $result->getArguments());
    }


    public function testResubmittedResponseWithConsumedFormUsesLandingPage(): void
    {
        $previous = [
            'id' => $this->postResponse(),
            'issuer' => self::IDP,
            'redirect' => self::SP . 'module.php/core/postredirect?RedirId=used',
        ];
        $controller = $this->controller($previous, landing: self::SP . 'home');
        $result = $controller->assertionConsumerService('test-sp');
        self::assertSame([self::SP . 'home'], $result->getArguments());
    }


    public function testConfiguredLandingPageHonoursTrustedDomains(): void
    {
        $this->postResponse();
        $previous = ['id' => '_first-response', 'issuer' => self::IDP, 'inResponseTo' => self::REQUEST_ID];
        $controller = $this->controller($previous, landing: 'https://unlisted.example.org/');
        $this->expectException(Error\Exception::class);
        $this->expectExceptionMessage('URL not allowed');
        $controller->assertionConsumerService('test-sp');
    }


    /**
     * @return array
     */
    public static function unrelatedSessions(): array
    {
        return [
            'expired session' => [false, self::REQUEST_ID, self::IDP],
            'different request' => [true, '_other-request', self::IDP],
            'different issuer' => [true, self::REQUEST_ID, 'https://other.example.org/'],
            'no saved request ID' => [true, null, self::IDP],
        ];
    }


    #[DataProvider('unrelatedSessions')]
    public function testUnmatchedResponseIsRejected(bool $valid, ?string $requestId, string $issuer): void
    {
        $this->postResponse();
        $previous = ['id' => '_first-response', 'issuer' => $issuer, 'inResponseTo' => $requestId];
        $controller = $this->controller($previous, $valid);
        $this->expectException(Error\Exception::class);
        $this->expectExceptionMessage('Unsolicited Response MUST NOT contain InResponseTo');
        $controller->assertionConsumerService('test-sp');
    }


    public function testCompletedPageRequiresTheSameActiveSession(): void
    {
        $page = $this->controller([])->loginCompleted('test-sp');
        self::assertSame('saml:sp/login_completed.twig', $page->getTemplateName());
        $this->expectException(Error\NoState::class);
        $this->controller([], false)->loginCompleted('test-sp');
    }
}
