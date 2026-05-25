<?php

class ChatToolRegistry {
    private ChatToolRepository $toolRepo;

    public function __construct(ChatToolRepository $toolRepo) {
        $this->toolRepo = $toolRepo;
    }

    public function findEnabled(string $name): ?array {
        return $this->toolRepo->findEnabled($name);
    }

    public function listEnabled(): array {
        return $this->toolRepo->listEnabled();
    }
}
