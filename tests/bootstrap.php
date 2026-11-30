<?php

declare(strict_types=1);
use Nowo\CrmKitBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\NotifyKitBundle\Contract\NotifierInterface;
use Nowo\TaskBoardBundle\Api\Operation\TaskApiTaskOperations;
use Nowo\TaskBoardBundle\Calendar\CalendarEventSourceInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

require_once __DIR__ . '/../vendor/autoload.php';

// Loads the DI configurator functions (service(), param(), …) defined in the same file as ContainerConfigurator, so
// static analysis finds them whatever the order it reads the tests in.
class_exists(ContainerConfigurator::class);

if (!class_exists(TaskApiTaskOperations::class)) {
    require_once __DIR__ . '/Stubs/TaskBoard/TaskBoard.php';
}

// 0.11.0: TaskBoard's calendar event source API (2.24+) and NotifyKit's contract, for the activities' bridges.
if (!interface_exists(CalendarEventSourceInterface::class)) {
    require_once __DIR__ . '/Stubs/TaskBoard/Calendar.php';
}

// 0.17.0: TaskBoard's teams, for the team directory bridge.
if (!class_exists('Nowo\\TaskBoardBundle\\Entity\\Team')) {
    require_once __DIR__ . '/Stubs/TaskBoard/Teams.php';
}

if (!interface_exists(NotifierInterface::class)) {
    require_once __DIR__ . '/Stubs/NotifyKit/NotifyKit.php';
}

if (!class_exists('Nowo\\MilkdownEditorBundle\\Form\\MilkdownEditorType')) {
    require_once __DIR__ . '/Stubs/MilkdownEditor/MilkdownEditorType.php';
}

if (!interface_exists(EncryptorRegistryInterface::class)) {
    require_once __DIR__ . '/Stubs/DoctrineEncrypt/DoctrineEncrypt.php';
}

if (!class_exists('ParagonIE\\Halite\\Alerts\\HaliteAlert')) {
    require_once __DIR__ . '/Stubs/Crypto/Halite.php';
}

if (!class_exists('Defuse\\Crypto\\Exception\\CryptoException')) {
    require_once __DIR__ . '/Stubs/Crypto/Defuse.php';
}

// The containers shared by the test kernels of one PHPUnit process (TestKernel::sharedDir()): remove those of the
// processes that ended (where the process table can be read; a running process keeps its own).
if (is_dir('/proc/self')) {
    foreach (glob(TestKernel::sharedDirPrefix() . '*', \GLOB_ONLYDIR) ?: [] as $sharedDir) {
        $pid = substr($sharedDir, strlen(TestKernel::sharedDirPrefix()));
        if (ctype_digit($pid) && !is_dir('/proc/' . $pid)) {
            (new Filesystem())->remove($sharedDir);
        }
    }
}
