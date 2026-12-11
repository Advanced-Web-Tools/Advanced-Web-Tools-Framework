<?php

namespace middleware;

use response\Response;

interface IMiddleware
{
    public function handle(): bool|Response|null;
}