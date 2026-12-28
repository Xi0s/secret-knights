<?php

declare(strict_types=1);

namespace SecretKnights;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => (string) getenv('APP_SECRET'),
            'router' => ['utf8' => true],
            'http_method_override' => false,
        ]);
        $container->services()->set(Api::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('api_create', '/api/rooms')->controller([Api::class, 'create'])->methods(['POST']);
        $routes->add('api_join', '/api/rooms/{room}/join')->controller([Api::class, 'join'])->methods(['POST']);
        $routes->add('api_recover', '/api/recover')->controller([Api::class, 'recover'])->methods(['POST']);
        $routes->add('api_session', '/api/session')->controller([Api::class, 'session'])->methods(['GET']);
        $routes->add('api_leave', '/api/leave')->controller([Api::class, 'leave'])->methods(['POST']);
        $routes->add('api_voice', '/api/voice')->controller([Api::class, 'voice'])->methods(['GET']);
        $routes->add('api_chat', '/api/chat')->controller([Api::class, 'chat'])->methods(['GET']);
        $routes->add('api_state', '/api/state')->controller([Api::class, 'state'])->methods(['GET']);
        $routes->add('api_action', '/api/action')->controller([Api::class, 'action'])->methods(['POST']);
    }
}
