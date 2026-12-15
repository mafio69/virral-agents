<?php

declare(strict_types=1);

namespace App\Controller;

use App\Infrastructure\Http\JsonResponder;
use App\Mapper\Chat\AddChatMessageInputMapper;
use App\Mapper\Chat\CreateChatInputMapper;
use App\Service\ChatService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ChatController
{
    public function __construct(
        private readonly CreateChatInputMapper $createChatInputMapper,
        private readonly AddChatMessageInputMapper $addChatMessageInputMapper,
        private readonly ChatService $chatService,
        private readonly \App\Service\ModelCatalogInterface $modelCatalog,
        private readonly ?\App\Service\SearchDiagnosticsInterface $searchDiagnostics = null,
        private readonly ?\App\Service\ResearchServiceInterface $research = null,
    ) {
    }

    public function list(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $modeParam = $request->getQueryParams()['mode'] ?? null;
        $mode = is_string($modeParam) && in_array($modeParam, ['chat', 'agent'], true) ? $modeParam : null;
        $chats = $this->chatService->getUserChats($userId, $mode);

        return JsonResponder::respond($response, $chats);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $data = (array)$request->getParsedBody();
        $input = $this->createChatInputMapper->map($data, $userId);
        $result = $this->chatService->createChat($input);

        return JsonResponder::respond($response, $result, 201);
    }

    public function get(ServerRequestInterface $request, ResponseInterface $response, int $id): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $result = $this->chatService->getChatWithMessages($id, $userId);

        return JsonResponder::respond($response, $result);
    }

    public function addMessage(ServerRequestInterface $request, ResponseInterface $response, int $id): ResponseInterface
    {
        @ignore_user_abort(true);
        $userId = (int)$request->getAttribute('userId');
        $data = (array)$request->getParsedBody();
        $input = $this->addChatMessageInputMapper->map($data, $id, $userId);
        $result = $this->chatService->addMessage($input);

        return JsonResponder::respond($response, $result, 201);
    }

    public function retryMessage(ServerRequestInterface $request, ResponseInterface $response, int $id, int $messageId): ResponseInterface
    {
        @ignore_user_abort(true);
        $userId = (int)$request->getAttribute('userId');
        $input = (new \App\Mapper\Chat\RetryMessageInputMapper())->map($id, $messageId, $userId);
        $result = $this->chatService->retryMessage($input);

        return JsonResponder::respond($response, $result, 201);
    }

    public function continueMessage(ServerRequestInterface $request, ResponseInterface $response, int $id, int $messageId): ResponseInterface
    {
        @ignore_user_abort(true);
        $userId = (int)$request->getAttribute('userId');
        $input = (new \App\Mapper\Chat\RetryMessageInputMapper())->map($id, $messageId, $userId);
        $result = $this->chatService->continueMessage($input);

        return JsonResponder::respond($response, $result, 201);
    }

    public function decideAgentApproval(ServerRequestInterface $request, ResponseInterface $response, int $id): ResponseInterface
    {
        @ignore_user_abort(true);
        $userId = (int)$request->getAttribute('userId');
        $data = (array)$request->getParsedBody();
        $decision = is_string($data['decision'] ?? null) ? $data['decision'] : '';
        $result = $this->chatService->decideAgentApproval($id, $userId, $decision);

        return JsonResponder::respond($response, $result);
    }

    public function agentAudit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $query = $request->getQueryParams();
        $limit = isset($query['limit']) && is_numeric($query['limit']) ? (int)$query['limit'] : 50;
        $entries = $this->chatService->getAgentAuditLog($userId, $limit);

        return JsonResponder::respond($response, ['entries' => $entries]);
    }

    public function agentResources(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $resources = $this->chatService->getAgentResources($userId);

        return JsonResponder::respond($response, $resources);
    }

    public function agentAddTokens(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $resources = $this->chatService->addExtraAgentTokens($userId);

        return JsonResponder::respond($response, $resources);
    }

    public function agentMemoryList(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $items = $this->chatService->listAgentMemory($userId);

        return JsonResponder::respond($response, ['items' => $items]);
    }

    public function agentMemoryCreate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $data = (array)$request->getParsedBody();
        $category = is_string($data['category'] ?? null) ? $data['category'] : 'fact';
        $title = is_string($data['title'] ?? null) ? $data['title'] : '';
        $content = is_string($data['content'] ?? null) ? $data['content'] : '';
        $item = $this->chatService->createAgentMemory($userId, $category, $title, $content);

        return JsonResponder::respond($response, ['item' => $item], 201);
    }

    public function agentMemoryUpdate(ServerRequestInterface $request, ResponseInterface $response, int $id): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $data = (array)$request->getParsedBody();
        $category = is_string($data['category'] ?? null) ? $data['category'] : 'fact';
        $title = is_string($data['title'] ?? null) ? $data['title'] : '';
        $content = is_string($data['content'] ?? null) ? $data['content'] : '';
        $item = $this->chatService->updateAgentMemory($id, $userId, $category, $title, $content);

        return JsonResponder::respond($response, ['item' => $item]);
    }

    public function agentMemoryDelete(ServerRequestInterface $request, ResponseInterface $response, int $id): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        $this->chatService->deleteAgentMemory($id, $userId);

        return JsonResponder::respond($response, ['deleted' => true]);
    }

    public function listConnections(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $connections = $this->modelCatalog->getConnections();
        $mode = $request->getQueryParams()['mode'] ?? null;
        if ($mode === 'agent') {
            $allowed = $this->chatService->getAgentAllowedProviders();
            $connections = array_values(array_filter(
                $connections,
                static fn (array $item): bool => in_array(strtolower((string) ($item['id'] ?? '')), $allowed, true),
            ));
        }

        return JsonResponder::respond($response, $connections);
    }

    public function searchStatus(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $status = $this->searchDiagnostics?->status() ?? ['available' => false, 'reason' => 'missing_configuration', 'searched' => false];
        return JsonResponder::respond($response, $status);
    }

    public function researchState(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('state', $request, $response);
    }
    public function researchPropose(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('propose', $request, $response);
    }
    public function researchDecide(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('decide', $request, $response);
    }
    public function researchSelect(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('select', $request, $response);
    }
    public function researchPrepare(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('prepare', $request, $response);
    }
    public function researchClear(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('clear', $request, $response);
    }
    public function researchCopyToDraft(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->researchCall('copySelectedToDraft', $request, $response);
    }

    private function researchCall(string $operation, ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userId = (int)$request->getAttribute('userId');
        [$scope, $args] = (new \App\Mapper\Chat\ResearchInputMapper())->map($operation, $request->getQueryParams(), (array)$request->getParsedBody());
        $service = $this->research ?? throw new \App\Exception\ServiceUnavailableException('Badanie źródeł jest niedostępne.');
        return JsonResponder::respond($response, $service->{$operation}($userId, $scope, ...$args));
    }

    public function listModels(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $input = (new \App\Mapper\Chat\ListModelsInputMapper())->map($request->getQueryParams());
        $models = $this->modelCatalog->getAvailableModels($input->connection);

        return JsonResponder::respond($response, $models);
    }
}
