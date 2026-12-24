<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link https://cakephp.org CakePHP(tm) Project
 * @since 1.0.0
 * @license https://opensource.org/licenses/mit-license.php MIT License
 */
namespace Authentication\Test\TestCase\Middleware;

use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Authentication\AuthenticationServiceProviderInterface;
use Authentication\Authenticator\ResultInterface;
use Authentication\Authenticator\UnauthenticatedException;
use Authentication\IdentityInterface;
use Authentication\Middleware\AuthenticationMiddleware;
use Authentication\Test\TestCase\AuthenticationTestCase as TestCase;
use Cake\Container\Container;
use Cake\Core\TestSuite\ContainerStubTrait;
use Cake\Http\Response;
use Cake\Http\ServerRequestFactory;
use Cake\Routing\Router;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use TestApp\Application;
use TestApp\Http\TestRequestHandler;

#[AllowMockObjectsWithoutExpectations]
class AuthenticationMiddlewareTest extends TestCase
{
    use ContainerStubTrait;

    /**
     * @var \Authentication\AuthenticationService
     */
    protected $service;

    /**
     * @var \TestApp\Application
     */
    protected $application;

    /**
     * Fixtures
     */
    protected array $fixtures = [
        'core.AuthUsers',
        'core.Users',
    ];

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new AuthenticationService([
            'authenticators' => [
                'Authentication.Form' => [
                    'identifier' => 'Authentication.Password',
                ],
            ],
        ]);
        $this->application = new Application('config');
    }

    public function testApplicationAuthentication(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->application);
        $middleware->process($request, $handler);

        /** @var AuthenticationService $service */
        $service = $handler->request->getAttribute('authentication');
        $this->assertInstanceOf(AuthenticationService::class, $service);

        $this->assertTrue($service->authenticators()->has('Form'));
    }

    /**
     * Test that the authenticated request is stored in Router so that errors
     * thrown by later middleware are rendered with the identity.
     */
    public function testRouterRequestIsUpdated(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        Router::setRequest($request);
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->service);
        $middleware->process($request, $handler);

        $routerRequest = Router::getRequest();
        $this->assertSame($handler->request, $routerRequest);
        $this->assertSame($this->service, $routerRequest->getAttribute('authentication'));
        $this->assertSame('mariano', $routerRequest->getAttribute('identity')->username);
        $this->assertNotNull($routerRequest->getAttribute('authenticationResult'));
    }

    public function testProviderAuthentication(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $provider = $this->createMock(AuthenticationServiceProviderInterface::class);
        $provider
            ->method('getAuthenticationService')
            ->willReturn($this->service);

        $middleware = new AuthenticationMiddleware($provider);
        $middleware->process($request, $handler);

        /** @var AuthenticationService $service */
        $service = $handler->request->getAttribute('authentication');
        $this->assertInstanceOf(AuthenticationService::class, $service);
        $this->assertSame($this->service, $service);
        $this->assertSame('identity', $service->getConfig('identityAttribute'));

        $this->assertTrue($service->authenticators()->has('Form'));
    }

    public function testApplicationAuthenticationRequestResponse(): void
    {
        $request = ServerRequestFactory::fromGlobals();
        $handler = new TestRequestHandler();

        $service = $this->createMock(AuthenticationServiceInterface::class);

        $service->method('authenticate')
            ->willReturn($this->createMock(ResultInterface::class));
        $service->method('getIdentityAttribute')->willReturn('identity');

        $application = $this->getMockBuilder(Application::class)
            ->setConstructorArgs(['config'])
            ->onlyMethods(['getAuthenticationService', 'middleware'])
            ->getMock();

        $application->expects($this->once())
            ->method('getAuthenticationService')
            ->with($request)
            ->willReturn($service);

        $middleware = new AuthenticationMiddleware($application);
        $middleware->process($request, $handler);
    }

    /**
     * testSuccessfulAuthentication
     *
     * @return void
     */
    public function testSuccessfulAuthentication(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->service);
        $middleware->process($request, $handler);

        $this->assertTrue($this->service->getResult()->isValid());

        $identity = $this->service->getIdentity();
        $this->assertInstanceOf(IdentityInterface::class, $identity);
    }

    /**
     * Test that session authenticator and a clearIdentity (logout) don't
     * result in the user still being logged in.
     *
     * @return void
     */
    public function testAuthenticationAndClearIdentityInteraction(): void
    {
        $request = ServerRequestFactory::fromGlobals([
            'REQUEST_URI' => '/testpath',
        ]);
        // Setup the request with a session so we can test it being cleared
        $request->getSession()->write('Auth', ['username' => 'mariano']);
        $service = new AuthenticationService([
            'authenticators' => [
                'Authentication.Session' => [
                    'identifier' => 'Authentication.Password',
                ],
            ],
        ]);
        $handler = new TestRequestHandler(function ($request) {
            $this->assertNotEmpty($request->getAttribute('identity'), 'Should have an identity present.');
            $this->assertNotEmpty($request->getSession()->read('Auth'), 'Should have session data.');

            $response = new Response();
            $result = $request->getAttribute('authentication')->clearIdentity($request, $response);

            return $result['response'];
        });

        $middleware = new AuthenticationMiddleware($service);
        $middleware->process($request, $handler);
        $this->assertNull($service->getAuthenticationProvider(), 'no authenticator anymore.');
        $this->assertNull($request->getSession()->read('Auth'), 'no more session data.');
    }

    /**
     * testSuccessfulAuthentication with custom identity attribute
     *
     * @return void
     */
    public function testSuccessfulAuthenticationWithCustomIdentityAttribute(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $this->service->setConfig([
            'identityAttribute' => 'customIdentity',
        ]);
        $middleware = new AuthenticationMiddleware($this->service);

        $middleware->process($request, $handler);

        $identity = $handler->request->getAttribute('customIdentity');
        $service = $handler->request->getAttribute('authentication');

        $this->assertInstanceOf(IdentityInterface::class, $identity);
        $this->assertInstanceOf(AuthenticationService::class, $service);
        $this->assertTrue($service->getResult()->isValid());
    }

    /**
     * testSuccessfulAuthenticationApplicationHook
     *
     * @return void
     */
    public function testSuccessfulAuthenticationApplicationHook(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->application);

        $middleware->process($request, $handler);

        $identity = $handler->request->getAttribute('identity');
        $service = $handler->request->getAttribute('authentication');

        $this->assertInstanceOf(IdentityInterface::class, $identity);
        $this->assertInstanceOf(AuthenticationService::class, $service);
        $this->assertTrue($service->getResult()->isValid());
    }

    /**
     * test success persist to session
     *
     * @return void
     */
    public function testSuccessfulAuthenticationPersistIdentity(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $this->service = new AuthenticationService([
            'authenticators' => [
                'Authentication.Form' => ['identifier' => 'Authentication.Password'],
                'Authentication.Session' => ['identifier' => 'Authentication.Password'],
            ],
        ]);
        $middleware = new AuthenticationMiddleware($this->service);

        $handler = new TestRequestHandler(function ($request): Response {
            $request->getAttribute('authentication');
            $this->assertNull($request->getAttribute('session')->read('Auth'));

            return new Response();
        });
        $middleware->process($request, $handler);

        $this->assertTrue($this->service->getResult()->isValid());

        // After the middleware is done session should be populated
        $this->assertSame('mariano', $request->getAttribute('session')->read('Auth.username'));
    }

    /**
     * testNonSuccessfulAuthentication
     *
     * @return void
     */
    public function testNonSuccessfulAuthentication(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'invalid', 'password' => 'invalid'],
        );
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->service);

        $middleware->process($request, $handler);

        $identity = $handler->request->getAttribute('identity');
        $service = $handler->request->getAttribute('authentication');

        $this->assertNull($identity);
        $this->assertInstanceOf(AuthenticationService::class, $service);
        $this->assertFalse($service->getResult()->isValid());
    }

    /**
     * test non-successful auth with a challenger
     *
     * @return void
     */
    public function testNonSuccessfulAuthenticationWithChallenge(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath', 'SERVER_NAME' => 'localhost'],
            [],
            ['username' => 'invalid', 'password' => 'invalid'],
        );
        $handler = new TestRequestHandler();

        $service = new AuthenticationService([
            'authenticators' => [
                'Authentication.HttpBasic' => ['identifier' => 'Authentication.Password'],
            ],
        ]);

        $middleware = new AuthenticationMiddleware($service);

        $response = $middleware->process($request, $handler);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('WWW-Authenticate'));
        $this->assertSame('', $response->getBody()->getContents());
    }

    /**
     * test unauthenticated errors being bubbled up when not caught
     * using backwards compatible middleware configuration.
     *
     * @return void
     */
    public function testUnauthenticatedNoRedirectMiddlewareConfiguration(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->expectException(UnauthenticatedException::class);
        $this->expectExceptionCode(401);

        $service = $this->service;
        $service->setConfig(['unauthenticatedRedirect' => null]);

        $middleware = new AuthenticationMiddleware($service);
        $middleware->process($request, $handler);
    }

    /**
     * test unauthenticated errors being bubbled up when not caught
     *
     * @return void
     */
    public function testUnauthenticatedNoRedirect(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );

        $this->expectException(UnauthenticatedException::class);
        $this->expectExceptionCode(401);

        $handler = new TestRequestHandler(function (): void {
            throw new UnauthenticatedException();
        });
        $middleware = new AuthenticationMiddleware($this->service);
        $middleware->process($request, $handler);
    }

    /**
     * test unauthenticated errors being converted into redirects when configured
     *
     * @return void
     */
    public function testUnauthenticatedRedirect(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->service->setConfig('unauthenticatedRedirect', '/users/login');
        $middleware = new AuthenticationMiddleware($this->service);
        $response = $middleware->process($request, $handler);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users/login', $response->getHeaderLine('Location'));
        $this->assertSame('', $response->getBody() . '');
    }

    /**
     * test unauthenticated errors being converted into redirects with a query param when configured
     * using backwards compatible configuration.
     *
     * @return void
     */
    public function testUnauthenticatedRedirectWithQueryBackwardsCompatible(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->service->setConfig([
            'unauthenticatedRedirect' => '/users/login',
            'queryParam' => 'redirect',
        ]);
        $middleware = new AuthenticationMiddleware($this->service);

        $response = $middleware->process($request, $handler);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users/login?redirect=%2Ftestpath', $response->getHeaderLine('Location'));
        $this->assertSame('', $response->getBody() . '');
    }

    /**
     * test unauthenticated errors being converted into redirects with a query param when configured
     *
     * @return void
     */
    public function testUnauthenticatedRedirectWithExistingQuery(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->service->setConfig([
            'unauthenticatedRedirect' => '/users/login?hello=world',
            'queryParam' => 'redirect',
        ]);
        $middleware = new AuthenticationMiddleware($this->service);

        $response = $middleware->process($request, $handler);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users/login?hello=world&redirect=%2Ftestpath', $response->getHeaderLine('Location'));
        $this->assertSame('', $response->getBody() . '');
    }

    /**
     * test unauthenticated errors being converted into redirects with a query param when configured
     *
     * @return void
     */
    public function testUnauthenticatedRedirectWithFragment(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );

        $middleware = new AuthenticationMiddleware($this->service);

        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->service->setConfig([
            'unauthenticatedRedirect' => '/users/login?hello=world#frag',
            'queryParam' => 'redirect',
        ]);
        $response = $middleware->process($request, $handler);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '/users/login?hello=world&redirect=%2Ftestpath#frag',
            $response->getHeaderLine('Location'),
        );
        $this->assertSame('', (string)$response->getBody());
    }

    /**
     * test unauthenticated errors being converted into redirects
     * base url should be ignored as Controller::redirect() would
     * be duplicated.
     *
     * @return void
     */
    public function testUnauthenticatedRedirectWithBase(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $request = $request->withAttribute('base', '/base');

        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });

        $this->service->setConfig([
            'unauthenticatedRedirect' => '/users/login',
            'queryParam' => 'redirect',
        ]);
        $middleware = new AuthenticationMiddleware($this->service);

        $response = $middleware->process($request, $handler);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users/login?redirect=%2Ftestpath', $response->getHeaderLine('Location'));
        $this->assertSame('', $response->getBody() . '');
    }

    /**
     * test unauthenticated redirects preserving path and query
     *
     * @return void
     */
    public function testUnauthenticatedRedirectWithQueryStringData(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath', 'QUERY_STRING' => 'a=b&c=d'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );

        $this->service->setConfig([
            'unauthenticatedRedirect' => '/users/login',
            'queryParam' => 'redirect',
        ]);

        $handler = new TestRequestHandler(function ($request): void {
            throw new UnauthenticatedException();
        });
        $middleware = new AuthenticationMiddleware($this->service);

        $response = $middleware->process($request, $handler);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users/login?redirect=%2Ftestpath%3Fa%3Db%26c%3Dd', $response->getHeaderLine('Location'));
        $this->assertSame('', $response->getBody() . '');
    }

    /**
     * testJwtTokenAuthorizationThroughTheMiddlewareStack
     *
     * @return void
     */
    public function testJwtTokenAuthorizationThroughTheMiddlewareStack(): void
    {
        $data = [
            'sub' => 3,
            'id' => 3,
            'username' => 'larry',
            'firstname' => 'larry',
        ];

        $token = JWT::encode($data, 'secretKey0123456789secretKey0123456789', 'HS256');

        $this->service = new AuthenticationService([
            'authenticators' => [
                'Authentication.Form' => ['identifier' => 'Authentication.Password'],
                'Authentication.Jwt' => [
                    'secretKey' => 'secretKey0123456789secretKey0123456789',
                    'identifier' => 'Authentication.JwtSubject',
                ],
            ],
        ]);

        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/'],
        );
        $request = $request->withAddedHeader('Authorization', 'Bearer ' . $token);
        $handler = new TestRequestHandler();
        $middleware = new AuthenticationMiddleware($this->service);

        $middleware->process($request, $handler);

        $identity = $handler->request->getAttribute('identity');
        $service = $handler->request->getAttribute('authentication');

        $this->assertInstanceOf(IdentityInterface::class, $identity);
        $this->assertInstanceOf(AuthenticationService::class, $service);
        $this->assertTrue($service->getResult()->isValid());
        $this->assertEquals($data, $identity->getOriginalData()->getArrayCopy());
    }

    /**
     * testCookieAuthorizationThroughTheMiddlewareStack
     *
     * @return void
     */
    public function testCookieAuthorizationThroughTheMiddlewareStack(): void
    {
        $this->service = new AuthenticationService([
            'authenticators' => [
                'Authentication.Form' => ['identifier' => 'Authentication.Password'],
                'Authentication.Cookie' => ['identifier' => 'Authentication.Password'],
            ],
        ]);

        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/'],
            [],
            [
                'username' => 'mariano',
                'password' => 'password',
                'remember_me' => true,
            ],
        );

        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->service);
        $response = $middleware->process($request, $handler);

        $this->assertStringContainsString('CookieAuth=%5B%22mariano%22', $response->getHeaderLine('Set-Cookie'));
    }

    public function testMiddlewareInjectsServiceIntoDIC(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $middleware = new AuthenticationMiddleware($this->application);
        $middleware->process($request, $handler);

        $container = $this->application->getContainer();
        $this->assertInstanceOf(AuthenticationService::class, $container->get(AuthenticationService::class));
    }

    public function testMiddlewareInjectsServiceIntoDICCustomContainerInstance(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '/testpath'],
            [],
            ['username' => 'mariano', 'password' => 'password'],
        );
        $handler = new TestRequestHandler();

        $provider = $this->createMock(AuthenticationServiceProviderInterface::class);
        $provider
            ->method('getAuthenticationService')
            ->willReturn($this->service);
        $container = new Container();

        $middleware = new AuthenticationMiddleware($provider, $container);
        $middleware->process($request, $handler);

        $this->assertInstanceOf(AuthenticationService::class, $container->get(AuthenticationService::class));
    }
}
