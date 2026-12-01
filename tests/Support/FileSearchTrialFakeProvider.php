<?php

namespace Tests\Support;

use App\Models\RunFileSearch;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Stateful fake only. Reconstructed canonical identities never imply remote truth. */
final class FileSearchTrialFakeProvider
{
    private bool $present;

    private array $documents = [];

    private array $operationPolls = [];

    public function __construct(private readonly int $runId, private readonly bool $provisionalUploads = false)
    {
        $preparation = RunFileSearch::findOrFail($runId);
        $this->present = $preparation->remote_store_name !== null;
        foreach ($preparation->documents as $document) {
            if ($document->remote_document_name !== null && $document->status->value !== 'deleted') {
                $this->documents[$document->remote_document_name] = true;
            }
        }
    }

    public function __invoke(Request $request): PromiseInterface
    {
        $preparation = RunFileSearch::findOrFail($this->runId);
        $intent = $preparation->providerControl->busyIntent;
        $kind = $intent->kind->value;
        $resource = $intent->getAttribute('remote_resource_name');
        $id = $intent->run_document_id;
        $store = 'fileSearchStores/synthetic-linux';
        $method = str_starts_with($kind, 'delete_') ? 'DELETE' : (in_array($kind, ['create_store', 'start_upload', 'finish_upload'], true) ? 'POST' : 'GET');
        if ($request->method() !== $method || ! str_starts_with($request->url(), 'https://generativelanguage.googleapis.com/')) {
            throw new RuntimeException('Unexpected fake HTTP route or method.');
        }
        switch ($kind) {
            case 'create_store':
                $this->present = true;

                return Http::response(['name' => $store]);
            case 'start_upload':
                return Http::response('', 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/'.$store.':uploadToFileSearchStore?upload_id=doc-'.$id]);
            case 'finish_upload':
                $this->documents[$store.'/documents/doc-'.$id] = true;

                return Http::response(['name' => $store.'/upload/operations/op-'.$id,
                    ...($this->provisionalUploads ? [] : ['done' => true]),
                    'response' => ['parent' => $store, 'documentName' => $store.'/documents/doc-'.$id]], 200, ['X-Goog-Upload-Status' => 'final']);
            case 'get_operation':
                $name = $store.'/upload/operations/op-'.$id;
                if (! $this->provisionalUploads || $resource !== $name
                    || $request->url() !== 'https://generativelanguage.googleapis.com/v1beta/'.$name) {
                    throw new RuntimeException('Unexpected fake operation GET.');
                }
                $poll = $this->operationPolls[$name] = ($this->operationPolls[$name] ?? 0) + 1;

                return Http::response(['name' => $name, ...($poll >= 3 ? ['done' => true] : []),
                    ...($poll === 2 ? [] : ['response' => ['parent' => $store, 'documentName' => $store.'/documents/doc-'.$id]])]);
            case 'get_document':
                return isset($this->documents[$resource]) ? Http::response(['name' => $resource, 'state' => 'STATE_ACTIVE']) : Http::response(['error' => ['status' => 'NOT_FOUND']], 404);
            case 'get_store':
                return $this->present ? Http::response(['name' => $store]) : Http::response(['error' => ['status' => 'NOT_FOUND']], 404);
            case 'list_documents':
                return Http::response(['documents' => array_map(fn ($name) => ['name' => $name, 'state' => 'STATE_ACTIVE'], array_keys($this->documents))]);
            case 'delete_document':
                unset($this->documents[$resource]);

                return Http::response('{}');
            case 'delete_store':
                if ($this->documents !== [] || $request['force'] !== 'false') {
                    throw new RuntimeException('Unsafe fake store deletion.');
                }
                $this->present = false;

                return Http::response('{}');
            default:
                throw new RuntimeException('Unexpected fake HTTP operation.');
        }
    }
}
