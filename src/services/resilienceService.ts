/**
 * Frontend Service for Admin Resilience, Synchronisation & Bandwidth Monitoring
 */

import { apiClient } from '../lib/apiClient';
import type { ApiResponse } from '../types';

export interface ResilienceOverviewData {
  node: {
    role: 'cloud' | 'local';
    node_id: string;
    restaurant_link_down: boolean;
    registered_nodes: Array<{
      node_id: string;
      lan_ip: string | null;
      app_version: string | null;
      pending_outbox_count: number;
      last_seen_at: string;
    }>;
    checkpoints: Array<{
      stream_name: string;
      cursor_value: string;
      last_synced_at: string | null;
      last_status: string;
      last_error: string | null;
    }>;
  };
  sync: {
    outbox_summary: {
      pending: number;
      processing: number;
      retrying: number;
      synced: number;
      conflict: number;
      failed: number;
      requires_review: number;
    };
    failed_events: Array<{
      id: number;
      event_id: string;
      entity_type: string;
      entity_uuid: string;
      operation: string;
      origin_node_id: string;
      status: string;
      attempt_count: number;
      next_retry_at: string | null;
      last_error: string | null;
      occurred_at: string;
    }>;
    open_conflicts: Array<{
      id: number;
      event_id: string;
      entity_type: string;
      entity_uuid: string;
      conflict_type: string;
      local_snapshot_json: string | null;
      cloud_snapshot_json: string | null;
      resolution_status: string;
      created_at: string;
    }>;
    pending_confirm_remote_orders: number;
    unverified_transactions: number;
  };
  bandwidth: {
    settings: {
      plan_allocation_gb: number;
      target_budget_gb: number;
      manual_hosting_used_gb: number | null;
      manual_updated_at: string | null;
      notes: string | null;
    };
    summary: {
      app_measured_bytes: number;
      app_measured_gb: number;
      hosting_reported_gb: number | null;
      effective_used_gb: number;
      remaining_target_gb: number;
      remaining_plan_gb: number;
      pct_of_target_30gb: number;
      pct_of_plan_60gb: number;
      projected_month_end_gb: number;
      alert_level: 'normal' | 'warning' | 'high' | 'critical';
      month_requests: number;
      month_errors: number;
    };
    daily_trend: Array<{
      metric_date: string;
      requests: number;
      bytes_out: number;
      errors: number;
    }>;
    top_endpoints: Array<{
      endpoint_key: string;
      http_method: string;
      module_category: string;
      requests: number;
      bytes_out: number;
      avg_ms: number;
      max_ms: number;
      errors: number;
    }>;
    module_breakdown: Array<{
      module_category: string;
      requests: number;
      bytes_out: number;
      errors: number;
    }>;
  };
}

export async function getResilienceOverview(): Promise<ApiResponse<ResilienceOverviewData>> {
  return apiClient.get<ApiResponse<ResilienceOverviewData>>('/admin/resilience/overview');
}

export async function updateBandwidthSettings(payload: {
  plan_allocation_gb: number;
  target_budget_gb: number;
  manual_hosting_used_gb?: number | null;
  notes?: string;
}): Promise<ApiResponse<null>> {
  return apiClient.put<ApiResponse<null>>('/admin/bandwidth/settings', payload);
}

export async function retryFailedSyncEvents(eventId?: string): Promise<ApiResponse<{ requeued_count: number }>> {
  return apiClient.post<ApiResponse<{ requeued_count: number }>>('/admin/sync/retry', eventId ? { event_id: eventId } : {});
}

export async function resolveSyncConflict(payload: {
  conflict_id: number;
  resolution: 'resolved_accept_local' | 'resolved_accept_cloud' | 'compensated';
  notes: string;
}): Promise<ApiResponse<null>> {
  return apiClient.post<ApiResponse<null>>('/admin/sync/resolve-conflict', payload);
}
