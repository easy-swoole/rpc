<?php

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use EasySwoole\Rpc\AbstractInterface\AbstractService;
use EasySwoole\Rpc\AbstractInterface\AbstractServiceModule;
use EasySwoole\Rpc\Attribute\RpcAction;
use EasySwoole\Rpc\Config\RpcConfig;
use EasySwoole\Rpc\Config\SecurityConfig;
use EasySwoole\Rpc\Config\ServerConfig;
use EasySwoole\Rpc\Rpc;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// 临时选择本机可用端口，随后由 RPC TCP 进程池共用该端口。
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
check($probe !== false, 'Unable to allocate test port: ' . $error);
$address = stream_socket_get_name($probe, false);
$port = (int) substr($address, strrpos($address, ':') + 1);
fclose($probe);

$rpc = new Rpc(new RpcConfig(
    server: new ServerConfig(listenAddress: '127.0.0.1', listenPort: $port),
    security: new SecurityConfig(apiKey: 'registry-test-key'),
));
$service = new class extends AbstractService {
    public function serviceName(): string { return 'Registry'; }
};
$service->addModule(new class extends AbstractServiceModule {
    public function moduleName(): string { return 'Echo'; }

    #[RpcAction]
    public function value(mixed $arg): mixed { return $arg; }
});
$rpc->server()->registerService($service);
$registry = new ProcessRegistry();
$rpc->attachRegistry($registry);
check(count($registry->getProcessList()) === 4, 'Expected three TCP processes and an assist worker.');

$supervisor = new ProcessSupervisor($registry);
$failure = null;
try {
    $supervisor->start();
    Swoole\Coroutine\run(static function () use ($rpc, &$failure): void {
        try {
            $deadline = microtime(true) + 3;
            while ($rpc->getNodeManager()->getNodes('Registry') === []) {
                check(microtime(true) < $deadline, 'Node was not published after TCP listen.');
                Swoole\Coroutine::sleep(0.02);
            }
            $batch = $rpc->client()->buildRequest();
            $batch->addCall('Registry.Echo.value')->setArg(['id' => 1001]);
            $response = $batch->exec()['Registry.Echo.value'];
            check($response->isSuccess(), 'Standalone RPC call failed.');
            check($response->getResult() === ['id' => 1001], 'Unexpected standalone RPC result.');
        } catch (Throwable $error) {
            $failure = $error;
        }
    });
    if ($failure !== null) {
        throw $failure;
    }
} finally {
    $supervisor->shutdown();
    $deadline = microtime(true) + 4;
    while ($supervisor->hasChildren() && microtime(true) < $deadline) {
        $supervisor->wait(false);
        usleep(10_000);
    }
    if ($supervisor->hasChildren()) {
        // 测试失败时也回收子进程，避免遗留监听 socket。
        foreach ($registry->getProcessInfoList() as $info) {
            if ($info['shutdownAt'] === null) {
                $supervisor->kill($info['processId']);
            }
        }
        while ($supervisor->hasChildren()) {
            $supervisor->wait();
        }
        throw new RuntimeException('Standalone RPC processes did not stop cleanly.');
    }
}
check($rpc->getNodeManager()->getNodes('Registry') === [], 'Node remained online after shutdown.');
$info = $registry->getProcessInfoList();
check(count($info) === 4, 'Expected all four processes in the caller registry.');
foreach ($info as $process) {
    check($process['shutdownAt'] !== null, 'Process did not report shutdown.');
}
echo "PASS: caller-owned ProcessSupervisor starts RPC without Swoole Server and shuts down cleanly", PHP_EOL;
