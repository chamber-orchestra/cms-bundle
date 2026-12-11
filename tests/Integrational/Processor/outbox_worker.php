<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Integrational\OutboxImageKernel;

require __DIR__.'/../../bootstrap.php';

$kernel = new OutboxImageKernel('test', false);
$kernel->boot();

switch ($argv[1] ?? '') {
    case 'command':
        $app = new Application($kernel);
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArrayInput(['command' => 'chamber:file:outbox:process']), $out);
        echo trim($out->fetch()), "\n", 'exit=', $code, "\n";
        exit($code);
    case 'info':
        $files = [];
        foreach ([ChamberOrchestra\FileBundle\Outbox\Outbox::class, ChamberOrchestra\FileBundle\Handler\Handler::class, ChamberOrchestra\ImageBundle\EventSubscriber\FileRemoveSubscriber::class] as $class) {
            $files[$class] = new ReflectionClass($class)->getFileName();
        }
        echo json_encode($files);
        exit(0);
}
fwrite(\STDERR, "unknown action\n");
exit(2);
