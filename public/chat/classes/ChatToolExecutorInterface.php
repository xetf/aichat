<?php

interface ChatToolExecutorInterface {
    public function execute(array $tool, array $arguments, array $context = []): array;
}
