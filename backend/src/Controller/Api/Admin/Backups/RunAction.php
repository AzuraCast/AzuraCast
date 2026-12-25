<?php

declare(strict_types=1);

namespace App\Controller\Api\Admin\Backups;

use App\Controller\SingleActionInterface;
use App\Entity\Api\TaskWithLog;
use App\Http\Response;
use App\Http\ServerRequest;
use App\Message\BackupMessage;
use App\OpenApi;
use App\Utilities\File;
use App\Utilities\Types;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Messenger\MessageBus;

#[
    OA\Post(
        path: '/admin/backups/run',
        operationId: 'postAdminDoBackup',
        summary: 'Initialize a manual backup.',
        tags: [OpenApi::TAG_ADMIN_BACKUPS],
        responses: [
            new OpenApi\Response\Success(
                content: new OA\JsonContent(
                    ref: TaskWithLog::class
                )
            ),
            new OpenApi\Response\AccessDenied(),
            new OpenApi\Response\NotFound(),
            new OpenApi\Response\GenericError(),
        ]
    )
]
final readonly class RunAction implements SingleActionInterface
{
    public function __construct(
        private MessageBus $messageBus,
    ) {
    }

    public function __invoke(
        ServerRequest $request,
        Response $response,
        array $params
    ): ResponseInterface {
        $data = (array)$request->getParsedBody();

        $tempFile = File::generateTempPath('backup.log');
        touch($tempFile);

        $storageLocationId = Types::intOrNull($data['storage_location'] ?? null);
        if ($storageLocationId === null || $storageLocationId <= 0) {
            throw new InvalidArgumentException(
                'A storage location is required to trigger backups via the web interface.'
            );
        }

        $message = new BackupMessage();
        $message->storageLocationId = $storageLocationId;
        $message->path = $data['path'] ?? null;
        $message->excludeMedia = $data['exclude_media'] ?? false;
        $message->outputPath = $tempFile;
        $this->messageBus->dispatch($message);

        $router = $request->getRouter();
        return $response->withJson(
            new TaskWithLog(
                $router->named(
                    'api:admin:backups:log',
                    ['path' => basename($tempFile)]
                )
            )
        );
    }
}
