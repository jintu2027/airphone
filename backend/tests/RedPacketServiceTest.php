<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/RedPacketService.php';

use Airphone\RedPacketService;

function check(bool $condition,string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$reflection=new ReflectionClass(RedPacketService::class);
$service=$reflection->newInstanceWithoutConstructor();
$units=$reflection->getMethod('units');
$decimal=$reflection->getMethod('decimal');
$split=$reflection->getMethod('split');

check($units->invoke($service,'1')===10000,'whole U converts to 1e4 units');
check($units->invoke($service,'0.0001')===1,'smallest unit converts exactly');
check($units->invoke($service,'12.3400')===123400,'four decimal places convert exactly');
check($units->invoke($service,'999999999.9999')===9999999999999,'maximum supported amount converts without float');
check($decimal->invoke($service,123401)==='12.3401','integer units format to four decimal places');
check($decimal->invoke($service,-1)==='-0.0001','negative smallest unit formats correctly');
check($decimal->invoke($service,-12345)==='-1.2345','negative fractional amount formats correctly');
check($decimal->invoke($service,-10000)==='-1.0000','negative whole amount formats correctly');

foreach (['-1','01','1.00000','1000000000','1.'] as $invalid) {
    $thrown=false;
    try { $units->invoke($service,$invalid); } catch (Throwable) { $thrown=true; }
    check($thrown,"invalid amount rejected: {$invalid}");
}

foreach ([[1,1],[10,3],[10000,100],[1000000,17]] as [$total,$count]) {
    $parts=$split->invoke($service,$total,$count);
    check(count($parts)===$count,"split returns {$count} parts");
    check(array_sum($parts)===$total,'split preserves the exact total');
    foreach ($parts as $part) check($part>=1,'each split part is positive');
}

echo "RedPacketService unit tests passed.\n";
