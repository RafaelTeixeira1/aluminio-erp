<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\OperationsBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupDownloadController extends Controller
{
    /**
     * Gera um backup e entrega o arquivo: o disco do servidor pode ser apagado a cada deploy.
     */
    public function __invoke(Request $request, OperationsBackupService $backupService, AuditLogService $auditLogService): StreamedResponse
    {
        $path = $backupService->createBackup('download')['path'];

        $auditLogService->record(action: 'backup.downloaded', userId: $request->user()?->id, payload: ['path' => $path]);

        return Storage::disk('local')->download($path);
    }
}
