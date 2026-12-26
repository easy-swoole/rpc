<?php

namespace EasySwoole\Rpc\Server;

use EasySwoole\Process\Socket\AbstractTcpProcess;
use EasySwoole\Process\Socket\TcpProcessConfig;
use EasySwoole\Rpc\Config\ProtocolConfig;
use EasySwoole\Rpc\Protocol\PayloadSigner;
use EasySwoole\Rpc\Protocol\Protocol;
use EasySwoole\Rpc\Protocol\RequestFrame;
use Swoole\Coroutine\Socket;
use Swoole\Timer;

/** @internal */
final class RpcTcpProcess extends AbstractTcpProcess
{
    private ?int $heartbeatTimerId = null;

    public function __construct(
        TcpProcessConfig $config,
        private readonly int $index,
        private readonly TcpProcessHeartbeats $heartbeats,
        private readonly ProtocolConfig $protocolConfig,
        private readonly PayloadSigner $signer,
        private readonly ServerRequestHandler $handler,
    ) {
        parent::__construct($config);
    }

    protected function onListenReady(): void
    {
        // 新进程组件在 listen 成功后调用此钩子，首条心跳即表示端口已经可用。
        $this->heartbeats->refresh($this->index);
        $this->heartbeatTimerId = Timer::tick(
            TcpProcessHeartbeats::INTERVAL_MS,
            fn () => $this->heartbeats->refresh($this->index),
        );
    }

    protected function onAccept(Socket $socket): void
    {
        try {
            // 包头和包体共享一个读包期限，验签通过后才开始读包体。
            $deadline = hrtime(true) + $this->protocolConfig->requestReadTimeoutMs * 1_000_000;
            $header = $this->read($socket, RequestFrame::HEADER_BYTES, $deadline);
            if ($header === null) {
                return;
            }
            $frame = RequestFrame::inspect($header, $this->protocolConfig->maxPackageSize, $this->signer);
            if ($frame === null) {
                return;
            }
            $payload = $this->read($socket, $frame['length'], $deadline);
            if ($payload === null) {
                return;
            }
            $validHash = hash_equals($frame['hash'], hash('sha256', $payload, true));
            if (hrtime(true) >= $deadline) {
                return;
            }
            // 固定包头已通过验签，包体出错可以返回具体原因。
            $response = $validHash
                ? $this->handler->handlePacket($payload)
                : $this->handler->illegalPackage('body hash mismatch');
            // 短连接上的对端可能已结束等待。
            $socket->sendAll(Protocol::pack($response), $this->protocolConfig->requestReadTimeoutMs / 1000);
        } finally {
            $socket->close();
        }
    }

    protected function onShutDown(): void
    {
        if ($this->heartbeatTimerId !== null) {
            Timer::clear($this->heartbeatTimerId);
            $this->heartbeatTimerId = null;
        }
        $this->heartbeats->remove($this->index);
        // 父类关闭监听 socket，唤醒正在等待 accept() 的协程。
        parent::onShutDown();
    }

    private function read(Socket $socket, int $length, int|float $deadline): ?string
    {
        $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
        if ($remaining <= 0) {
            return null;
        }
        $data = $socket->recvAll($length, $remaining);
        return is_string($data) && strlen($data) === $length && hrtime(true) < $deadline ? $data : null;
    }
}
