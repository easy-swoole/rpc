<?php

namespace EasySwoole\Rpc\Tests;

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Rpc\Rpc;
use EasySwoole\Rpc\Tests\Fixtures\TestService;
use EasySwoole\Rpc\Config\RpcConfig;
use EasySwoole\Rpc\Config\RpcDependencies;
use EasySwoole\Rpc\Config\DiscoveryConfig;
use EasySwoole\Rpc\Config\ServerConfig;
use EasySwoole\Rpc\Utility\SwooleTableNodeManager;
use EasySwoole\Rpc\Exception\RpcException;
use EasySwoole\Rpc\Config\ProtocolConfig;
use PHPUnit\Framework\TestCase;

final class RpcTest extends TestCase
{
    public function testUsesSharedSwooleTableManagerByDefault(): void
    {
        $rpc = new Rpc();
        self::assertInstanceOf(SwooleTableNodeManager::class, $rpc->getNodeManager());
        self::assertSame($rpc->getNodeManager(), $rpc->getNodeManager());
        self::assertSame($rpc->server(), $rpc->server());
    }

    public function testRpcInstancesAreIndependent(): void
    {
        $first = new Rpc();
        $second = new Rpc();
        self::assertNotSame($first, $second);
        self::assertNotSame($first->getNodeManager(), $second->getNodeManager());
        self::assertNotSame($first->server(), $second->server());
    }

    public function testPassesServerConfigToServer(): void
    {
        $config = new ServerConfig(advertiseHost: '10.0.0.2', listenPort: 9700);
        $rpc = new Rpc(config: new RpcConfig(server: $config));
        self::assertSame($config, $rpc->server()->getConfig());
    }

    public function testConfigCreatesImmutableDefaultsAndExposesGetters(): void
    {
        $config = new RpcConfig();
        self::assertInstanceOf(ServerConfig::class, $config->getServer());
        self::assertInstanceOf(DiscoveryConfig::class, $config->getDiscovery());
        self::assertInstanceOf(ProtocolConfig::class, $config->getProtocol());
        self::assertSame($config->getServer(), $config->getServer());
        self::assertSame($config->getDiscovery(), $config->getDiscovery());
    }

    public function testDiscoveryConfigurationRejectsImplicitlyInvalidBroadcastSetup(): void
    {
        $this->expectException(RpcException::class);
        new DiscoveryConfig(broadcast: true, broadcastAddresses: []);
    }

    public function testDiscoveryConfigurationNormalizesBroadcastTargetsOnce(): void
    {
        $config = new DiscoveryConfig(
            broadcast: true,
            broadcastAddresses: ['255.255.255.255:9600', 'rpc-discovery.local:9700'],
        );

        self::assertSame([
            ['255.255.255.255', 9600],
            ['rpc-discovery.local', 9700],
        ], $config->broadcastTargets());
    }

    public function testProtocolConfigurationRejectsInvalidPackageSize(): void
    {
        $this->expectException(RpcException::class);
        new ProtocolConfig(maxPackageSize: 3);
    }

    public function testDependenciesCreateDefaultComponents(): void
    {
        $dependencies = new RpcDependencies();
        self::assertInstanceOf(SwooleTableNodeManager::class, $dependencies->getNodeManager());
        self::assertSame($dependencies->getNodeManager(), $dependencies->getNodeManager());
    }

    public function testRpcUsesInjectedDependencies(): void
    {
        $manager = new SwooleTableNodeManager(16);
        $rpc = new Rpc(dependencies: new RpcDependencies(nodeManager: $manager));
        self::assertSame($manager, $rpc->getNodeManager());
    }

    public function testDiscoveryConfigIsImmutable(): void
    {
        $config = new DiscoveryConfig(listen: false);
        $this->expectException(\Error::class);
        $config->listen = true;
    }

    public function testUdpDiscoveryIsDisabledByDefault(): void
    {
        $config = new DiscoveryConfig();

        self::assertFalse($config->listen);
        self::assertFalse($config->broadcast);
    }

    public function testDiscoveryConfigRejectsInvalidSocketRetryIntervalWhenEnabled(): void
    {
        $this->expectException(RpcException::class);
        new DiscoveryConfig(listen: true, socketRetryIntervalMs: 0);
    }

    public function testAttachesToCallerRegistryAlongsideOtherProcesses(): void
    {
        $registry = new ProcessRegistry();
        $other = new class((new ProcessConfig('other-process'))->setProcessName('other-process')->setProcessGroup('test')) extends AbstractProcess {
            protected function run(mixed $arg): void {}
        };
        $registry->addProcess($other);
        $rpc = new Rpc();
        $rpc->server()->registerService(new TestService());

        self::assertSame($rpc, $rpc->attachRegistry($registry));
        self::assertCount(5, $registry->getProcessList());
        self::assertSame($other, $registry->getProcess('other-process'));
        self::assertSame([], $registry->getProcessInfoList());

        // 登记 RPC 后调用方仍能继续向同一个注册表添加自己的进程。
        $registry->addProcess(new class((new ProcessConfig('another-process'))->setProcessName('another-process')->setProcessGroup('test')) extends AbstractProcess {
            protected function run(mixed $arg): void {}
        });
        self::assertCount(6, $registry->getProcessList());
    }

    public function testConfiguresServerRuntimeErrorHandler(): void
    {
        $rpc = new Rpc();
        $serverHandler = static function (string $message): void {};

        self::assertSame($rpc->server(), $rpc->server()->setOnRuntimeError($serverHandler));
        self::assertSame($serverHandler, (new \ReflectionProperty($rpc->server(), 'onRuntimeError'))->getValue($rpc->server()));
        self::assertSame($rpc->client(), $rpc->client());
    }
}
