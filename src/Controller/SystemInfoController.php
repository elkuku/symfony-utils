<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Controller;

use Elkuku\SymfonyUtils\Service\SystemInfo;
use Symfony\Component\HttpFoundation\JsonResponse;

class SystemInfoController
{
    public function __construct(private readonly SystemInfo $systemInfo)
    {
    }

    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->systemInfo->getInfo());
    }
}
