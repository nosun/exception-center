# 临时诊断命令与业务CLI采集边界

## 机制

异常中心通过Laravel Handler调用客户端report(Throwable, context)采集未处理异常，不是监听或解析CLI的标准输出、标准错误。ExceptionContextFactory已将控制台来源标为service=console，但默认没有命令名；ThrowableNormalizer仍将捕获的异常默认标为application/P2。因此在应用内bootstrap之后执行的临时查询，若异常未捕获，也会进入正常异常通道。应用日志未见同条记录不能独自证明采集方式是标准输出监听。

CLI、Tinker、Standard input code都是执行方式，不能自动等同于诊断行为。定时任务、队列worker和真实业务补偿也可能通过CLI甚至标准输入执行。不能按PHP_SAPI、堆栈中出现Standard input code或任意CLI身份全局忽略/降级。

诊断归因必须结合完整异常链和实际业务入口。日志或finally中的后续异常可能覆盖对外summary；仅看summary、仅看链上第一个异常、或看到Undefined variable都不足以判定为诊断产物。

## 当前执行规则

1. 一次性只读诊断先查看当前表结构/类路径，只查询有界的授权业务范围。
2. 在本次诊断脚本最外层捕获异常，以非零退出码向执行者报告失败；异常不再作为未捕获异常落入Laravel全局Handler。输出只包括诊断失败标记、异常类和位置，不打印凭据、SQL绑定、请求正文或完整SDK错误。
3. 业务Artisan、scheduler、worker、生产补偿继续保留正常异常上报，不套用诊断脚本的抑制规则。若脚本包含业务写入，不得为减少噪音套用只读诊断模式。
4. 已经确定源于一次性错误查询的具体事件，可保留事件与诊断证据后人工标ignored，并记录diagnostic_command_artifact。不能将同一异常类或整个CLI来源加入忽略名单。
5. 若一个ignored分组后续混入业务命令异常，应重新核对并打开；来源不是现有分组指纹的一部分时，诊断和业务可能聚合到同一组，不能沿用旧归因永久屏蔽。

应用根目录中的示意骨架（只在确认的只读诊断中使用，不执行任何业务重跑）：

```php
try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    // 仅执行已确认结构、有界的只读查询。
} catch (\Throwable $exception) {
    fwrite(STDERR, json_encode([
        'diagnostic_failed' => true,
        'exception_class' => $exception::class,
        'file' => basename($exception->getFile()),
        'line' => $exception->getLine(),
    ], JSON_UNESCAPED_UNICODE).PHP_EOL);
    exit(1);
}
```

不能把单次诊断需求写成生产.env的EXCEPTION_CENTER_ENABLED=false，也不能清全局配置缓存达到禁报目的。仅设置shell环境变量也可能被Laravel现存配置缓存覆盖，不能据此宣称已只对当前进程生效。

## 后续分类改进的条件

若诊断来源持续造成噪音，再通过明确的、仅当前进程的执行上下文标记区分诊断和业务，例如execution_origin，而不是猜测堆栈字符串。届时需要一起审查客户端、传输合同、分组指纹及扫描通知策略：当前传输category只允许既有枚举，不能单方添加diagnostic；扫描器也不会仅因P4自动停止通知，不能只改severity就宣称已降噪。

当前选择不修改全局采集、category枚举、严重性规则或扫描器。先落实诊断脚本局部异常处理，保留真实业务CLI故障可见性。
