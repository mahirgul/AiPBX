<?php

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Restores superglobals after each test so session/request mutations in one
 * test cannot leak into subsequent tests (especially under random execution order).
 */
trait ResetsSuperglobals
{
    /** @var array<string, mixed> */
    private array $savedServerSuperglobal = [];

    /** @var array<string, mixed> */
    private array $savedEnvSuperglobal = [];

    #[Before]
    protected function snapshotSuperglobals(): void
    {
        $this->savedServerSuperglobal = $_SERVER;
        $this->savedEnvSuperglobal = $_ENV;
    }

    #[After]
    protected function restoreSuperglobals(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $_SERVER = $this->savedServerSuperglobal;
        $_ENV = $this->savedEnvSuperglobal;
    }
}
