<?php
declare(strict_types=1);
require __DIR__.'/../vendor/autoload.php';
use Nosun\ExceptionCenter\{ExceptionReporter};
use Nosun\ExceptionCenter\Data\{ExceptionContext,ExceptionEvent};
use Nosun\ExceptionCenter\Reporting\{SensitiveDataRedactor,FingerprintGenerator};
use Nosun\ExceptionCenter\Stores\InMemoryExceptionStore;

$checks=0;
function check(bool $condition,string $message): void { global $checks; $checks++; if (!$condition) throw new RuntimeException("FAIL: $message"); }
$redactor=new SensitiveDataRedactor();
$safe=$redactor->redact(['password'=>'secret','nested'=>['Authorization'=>'Bearer x','order_id'=>12345],'message'=>'ok']);
check($safe['password']==='[redacted]' && $safe['nested']['Authorization']==='[redacted]' && $safe['nested']['order_id']===12345,'sensitive values are redacted');
$context=new ExceptionContext('tradeExpress','tradeExpress','drw','testing','queue','SyncOrders');
$store=new InMemoryExceptionStore(); $reporter=new ExceptionReporter($store);
$id=$reporter->report(new RuntimeException('failed order 12345'),$context);
check(is_string($id) && count($store->all())===1,'Throwable is captured');
$manual=ExceptionEvent::manual('integration.yuntu.invalid_province','P2','invalid province 12345',source:$context);
check($reporter->capture($manual)===$manual->eventId,'manual event is captured');
$fp=new FingerprintGenerator();
$a=$fp->generate($store->all()[0]);
$second=$reporter->report(new RuntimeException('failed order 98765'),$context);
check($a===$fp->generate($store->all()[2]),'dynamic numbers do not change fingerprint');
$missingColumnA=ExceptionEvent::manual('Illuminate.Database.QueryException','P2',
    "SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' (SQL: update doriswedding.products set name,field_builtinbra",
    source:$context, category:'application');
$missingColumnB=ExceptionEvent::manual('Illuminate.Database.QueryException','P2',
    "SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' (SQL: update doriswedding.products set name,field_builtinbra,field_notes",
    source:$context, category:'application');
$differentColumn=ExceptionEvent::manual('Illuminate.Database.QueryException','P2',
    "SQLSTATE[42S22]: Unknown column 'field_boning' in 'field list' (SQL: update doriswedding.products set name,field_boning",
    source:$context, category:'application');
check($fp->generate($missingColumnA)===$fp->generate($missingColumnB),'SQL field-list changes do not split missing-column fingerprints');
check($fp->generate($missingColumnA)!==$fp->generate($differentColumn),'different missing columns remain distinct');
$quotedTable=ExceptionEvent::manual('Illuminate.Database.QueryException','P2',
    "SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' (SQL: update `doriswedding`.`products` set `name` = 'changed' )",
    source:$context, category:'application');
check($fp->generate($missingColumnA)===$fp->generate($quotedTable),'quoted and unquoted UPDATE tables normalize identically');
$variant = static fn (string $summary, ?ExceptionContext $scope = null): ExceptionEvent => ExceptionEvent::manual(
    'Illuminate.Database.QueryException', 'P2', $summary, source:$scope ?? $context, category:'application');
check($fp->generate($missingColumnA)!==$fp->generate($variant(str_replace('doriswedding.products','doriswedding.orders',$missingColumnA->summary))), 'different SQL tables remain distinct');
check($fp->generate($missingColumnA)!==$fp->generate($variant($missingColumnA->summary, new ExceptionContext('tradeExpress','tradeExpress','drb','testing','queue','SyncOrders'))), 'different sites remain distinct');
check($fp->generate($missingColumnA)!==$fp->generate($variant($missingColumnA->summary, new ExceptionContext('tradeExpress','tradeExpress','drw','testing','queue','ImportProducts'))), 'different operations remain distinct');
$missingSqlA=$variant("SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' truncated alpha");
$missingSqlB=$variant("SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' truncated beta");
check($fp->generate($missingSqlA)!==$fp->generate($missingSqlB),'missing table evidence does not cause speculative merging');
check($fp->generate($variant(str_replace('field_builtinbra','field_1234',$missingColumnA->summary)))!==$fp->generate($variant(str_replace('field_builtinbra','field_5678',$missingColumnA->summary))), 'numeric SQL identifiers remain distinct');
$failing=new ExceptionReporter(new class implements \Nosun\ExceptionCenter\Contracts\ExceptionStore { public function insert(ExceptionEvent $event): void { throw new RuntimeException('db down'); } });
check($failing->capture($manual)===null,'storage failure is fail-open');
$aggregator=new \Nosun\ExceptionCenter\Center\GroupAggregator();
$group1=$aggregator->add($store->all()[0]); $group2=$aggregator->add($store->all()[2]);
check($group2['occurrence_count']===2,'same fingerprint is aggregated');
$route=(new \Nosun\ExceptionCenter\Center\RouteMatcher([['project_code'=>'tradeExpress','instance_code'=>'drw','exception_type_pattern'=>'RuntimeException','agent_code'=>'express-agent']]))->match($store->all()[0]);
check($route['agent_code']==='express-agent','specific route wins');
try {
    require __DIR__ . "/sqs.php";
} catch (Throwable $failure) {
    fwrite(STDERR, $failure::class . ': ' . $failure->getMessage() . "\n");
    exit(1);
}
echo "{$checks} checks passed\n";
