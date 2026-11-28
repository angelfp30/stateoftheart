export interface BibliographicMetadata {
    title: string | null;
    authors: string[];
    year: number | null;
    journal: string | null;
    doi: string | null;
}

export interface DocumentSummary {
    bibliographic_metadata: BibliographicMetadata | null;
    can_edit_bibliography: boolean;
    id: number;
    original_name: string;
    size: number;
    status:
        | 'uploading'
        | 'stored'
        | 'upload_failed'
        | 'deleting'
        | 'deletion_failed';
    text_diagnostic: 'not_checked' | 'recovered' | 'not_recovered' | 'error';
    pdf_structure_status:
        | 'not_checked'
        | 'valid_by_local_parser'
        | 'invalid'
        | 'inconclusive';
    retry_available: boolean;
    can_download: boolean;
    can_delete: boolean;
}
export const documentStatusLabels: Record<DocumentSummary['status'], string> = {
    uploading: 'Carga pendiente',
    stored: 'Almacenado',
    upload_failed: 'Carga fallida',
    deleting: 'Eliminación pendiente',
    deletion_failed: 'Eliminación pendiente',
};
export const textDiagnosticLabels: Record<
    DocumentSummary['text_diagnostic'],
    string
> = {
    not_checked: 'Estructura aceptada; texto local no comprobado',
    recovered: 'Estructura aceptada; texto recuperado localmente',
    not_recovered: 'Estructura aceptada; no se detectó texto localmente',
    error: 'Estructura aceptada; falló la extracción local de texto',
};

export type UploadState =
    | 'pending'
    | 'uploading'
    | 'checking'
    | 'completed'
    | 'failed'
    | 'unconfirmed';

export interface UploadItem {
    id: number;
    file: File;
    state: UploadState;
    attempt: string | null;
    percentage: number | null;
    message: string;
}
