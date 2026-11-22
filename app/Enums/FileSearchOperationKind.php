<?php

namespace App\Enums;

enum FileSearchOperationKind: string
{
    case CreateStore = 'create_store';
    case StartUpload = 'start_upload';
    case FinishUpload = 'finish_upload';
    case GetStore = 'get_store';
    case GetOperation = 'get_operation';
    case GetDocument = 'get_document';
    case ListDocuments = 'list_documents';
    case ListStores = 'list_stores';
    case DeleteDocument = 'delete_document';
    case DeleteStore = 'delete_store';
}
