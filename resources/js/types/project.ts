export type ProjectStatus = 'draft' | 'deleting' | 'deletion_failed';

export interface ProjectSummary {
    id: number;
    title: string;
    status: ProjectStatus;
    documents_count: number;
    created_at: string;
    updated_at: string;
}

export interface ProjectDetail extends ProjectSummary {
    research_topic: string | null;
}

export const projectStatusLabels: Record<ProjectStatus, string> = {
    draft: 'Borrador',
    deleting: 'En eliminación',
    deletion_failed: 'Eliminación pendiente',
};
