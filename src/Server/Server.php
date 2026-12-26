<?php

namespace EasySwoole\Rpc\Server;

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\Socket\TcpProcessConfig;
use EasySwoole\Rpc\AbstractInterface\AbstractNodeManager;
use EasySwoole\Rpc\AbstractInterface\AbstractService;
use EasySwoole\Rpc\Config\DiscoveryConfig;
use EasySwoole\Rpc\Config\ProtocolConfig;
use EasySwoole\Rpc\Config\SecurityConfig;
use EasySwoole\Rpc\Config\ServerConfig;
use EasySwoole\Rpc\Exception\RpcException;
use EasySwoole\Rpc\Protocol\PayloadSigner;
use EasySwoole\Rpc\Protocol\ProtocolCodec;
use EasySwoole\Rpc\Protocol\Request;
use EasySwoole\Rpc\Protocol\Response;

final class Server
{
    private readonly ServiceRegistry $services;
    private readonly ServerRequestHandler $handler;
    private bool $registrationStarted = false;
    private mixed $onRuntimeError;

    public function __construct(
        private readonly AbstractNodeManager $nodeManager,
        private readonly ServerConfig $config = new ServerConfig(),
        private readonly DiscoveryConfig $discoveryConfig = new DiscoveryConfig(),
        private readonly SecurityConfig $securityConfig = new SecurityConfig(),
        private readonly ProtocolConfig $protocolConfig = new ProtocolConfig(),
        ?callable $onRuntimeError = null,
    ) {
        // 固定 nodeId 可在实例重启后覆盖旧记录，未配置时为当前实例生成 UUID。
        $this->services = new ServiceRegistry($nodeManager, $config, $config->nodeId ?? self::uuid());
        $this->handler = new ServerRequestHandler(
            $this->services,
            new ProtocolCodec(new PayloadSigner($securityConfig)),
            $protocolConfig,
        );
        $this->onRuntimeError = $onRuntimeError;
    }

    public function registerService(AbstractService $service): void { $this->services->register($service); }
    public function getConfig(): ServerConfig { return $this->config; }
    public function getServiceNode(string $name): ?ServiceNode { return $this->services->node($name); }
    /** @return array<string, ServiceNode> */
    public function allServiceNodes(): array { return $this->services->nodes(); }
    public function onlineService(string $name): bool { return $this->services->online($name); }
    public function heartbeatService(string $name): bool { return $this->services->heartbeat($name); }
    public function offlineService(string $name): bool { return $this->services->offline($name); }
    public function handle(Request $request): Response { return $this->handler->handle($request); }

    public function setOnException(?callable $callback): static
    {
        $this->handler->setOnException($callback);
        return $this;
    }

    public function setOnRuntimeError(callable $callback): static
    {
        if ($this->registrationStarted) {
            throw new RpcException('Runtime error handler must be configured before attachRegistry().');
        }
        $this->onRuntimeError = $callback;
        return $this;
    }

    public function attachRegistry(ProcessRegistry $registry): self
    {
        if ($this->registrationStarted) {
            throw new RpcException('RPC processes can only be registered once.');
        }
        $nodes = $this->services->nodes();
        if ($nodes !== []) {
            $this->assertNodeTtlIntervals();
        }

        // 进程持有此时的服务快照。登记开始后冻结定义，避免 fork 后各进程分叉。
        $this->registrationStarted = true;
        $this->services->freeze();
        $heartbeats = null;
        if ($nodes !== []) {
            // 共享表在 fork 前创建，记录 TCP 进程成功监听后的存活状态。
            $heartbeats = new TcpProcessHeartbeats($this->config->tcpProcessCount);
            $signer = new PayloadSigner($this->securityConfig);
            for ($index = 0; $index < $this->config->tcpProcessCount; $index++) {
                $processConfig = new TcpProcessConfig($this->config->listenAddress, $this->config->listenPort);
                $processConfig->setProcessName('rpc-tcp-' . $index);
                $processConfig->setProcessGroup('rpc');
                // Process 组件默认开启协程和 SO_REUSEPORT。
                $registry->addProcess(new RpcTcpProcess(
                    $processConfig,
                    $index,
                    $heartbeats,
                    $this->protocolConfig,
                    $signer,
                    $this->handler,
                ));
            }
        }

        // 纯客户端只需发现进程；无本机服务且未启用 UDP 时无需登记进程。
        if ($nodes !== [] || $this->discoveryConfig->listen || $this->discoveryConfig->broadcast) {
            $registry->addProcess(new AssistWorker(
                $nodes,
                $this->nodeManager,
                serverConfig: $this->config,
                discoveryConfig: $this->discoveryConfig,
                securityConfig: $this->securityConfig,
                onRuntimeError: $this->onRuntimeError,
                tcpHeartbeats: $heartbeats,
            ));
        }
        // 调用者决定通过 Swoole Server、ProcessSupervisor 或自己的入口启动注册表中的进程。
        return $this;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function assertNodeTtlIntervals(): void
    {
        $ttlSeconds = $this->nodeManager->nodeTtlSeconds();
        if ($ttlSeconds === null) {
            return;
        }
        $ttlMilliseconds = $ttlSeconds > intdiv(PHP_INT_MAX, 1000)
            ? PHP_INT_MAX
            : $ttlSeconds * 1000;
        if ($this->config->heartbeatIntervalMs >= $ttlMilliseconds) {
            throw new RpcException(sprintf(
                'Node TTL (%d ms) must be greater than the heartbeat interval (%d ms).',
                $ttlMilliseconds,
                $this->config->heartbeatIntervalMs,
            ));
        }
        if ($this->discoveryConfig->broadcast
            && $this->discoveryConfig->broadcastIntervalMs >= $ttlMilliseconds) {
            throw new RpcException(sprintf(
                'Node TTL (%d ms) must be greater than the discovery broadcast interval (%d ms).',
                $ttlMilliseconds,
                $this->discoveryConfig->broadcastIntervalMs,
            ));
        }
    }

}
