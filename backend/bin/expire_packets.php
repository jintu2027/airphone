<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Database.php';
require dirname(__DIR__).'/src/RedPacketService.php';

use Airphone\Database;
use Airphone\RedPacketService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

try {
    $db=Database::connect();
    $limit=isset($argv[1]) ? (int)$argv[1] : 100;
    if ($limit < 1 || $limit > 500) {
        fwrite(STDERR, "Batch size must be between 1 and 500.\n");
        exit(2);
    }
    $count=(new RedPacketService($db))->expireDue($limit);
    echo "Expired and refunded {$count} packet(s).\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
