import { api } from './api';

export type FeedbackReportType = 'bug' | 'feedback';

export type FeedbackSeverity = 'low' | 'medium' | 'high';

export type SubmitFeedbackPayload = {
  type: FeedbackReportType;
  description: string;
  severity?: FeedbackSeverity | null;
  metadata?: Record<string, unknown> | null;
};

export type SystemReportDto = {
  id: string;
  tenant_id: string;
  user_id: string;
  type: string;
  description: string;
  severity: string | null;
  metadata: Record<string, unknown> | null;
  status: string;
  created_at: string;
  updated_at: string;
};

export const feedbackReportService = {
  submit: (payload: SubmitFeedbackPayload) =>
    api.post<{ message: string; data: SystemReportDto }>('/v1/feedback/reports', payload),
  processDescription: (
    description: string,
    context?: {
      pathname?: string;
      report_type?: string;
      loc_page_id?: string;
      loc_function_id?: string;
    }
  ) =>
    api.post<{ improved_text: string }>('/v1/feedback/process-description', {
      description,
      ...(context ?? {}),
    }),
};
