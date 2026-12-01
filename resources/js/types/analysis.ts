export const analysisStatusLabels: Record<string, string> = {
    queued: 'En cola',
    running: 'En ejecución',
    interrupted: 'Interrumpido',
    completed: 'Completado',
    failed: 'Fallido',
    cancelled: 'Cancelado',
    pending: 'Pendiente',
    preparing: 'Preparando',
    indexing: 'Indexando',
    ready: 'Preparación lista',
    paused: 'En pausa',
    needs_review: 'Requiere revisión',
    waiting: 'En espera',
    active: 'En ejecución',
    awaiting_p5_p6: 'Pendiente de utilización y afirmaciones',
    revoked: 'Revocado',
    prepared: 'Solicitud preparada',
    sending: 'Solicitud enviada',
    response_recorded: 'Respuesta registrada',
    uncertain: 'Resultado incierto',
    blocked: 'Bloqueado',
};
export const stageLabels: Record<string, string> = {
    'F2.4': 'Recuperación de evidencia',
    P1: 'Extracción',
    P2: 'Hallazgos comparativos',
    P3: 'Selección',
    P4: 'Redacción',
    P5: 'Utilización de fuentes',
    P6: 'Afirmaciones y trazabilidad',
};
export interface AnalysisSummary {
    id: number;
    project_id: number;
    status: string;
    created_at: string;
    web_requested_at?: string | null;
    preparation_status?: string | null;
    processing_status?: string | null;
    started_at?: string | null;
    finished_at?: string | null;
    error_code?: string | null;
    completed_units?: number;
    total_units?: number;
    stages?: {
        id: number;
        stage: string;
        run_document_id: number | null;
        state: string;
        error_code: string | null;
    }[];
}
