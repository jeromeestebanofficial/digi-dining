import { api } from './api';
import type { SubscriptionPlan, ActiveSubscription } from '$lib/types';

// Subscription plan management for the SaaS layer
export const subscriptionService = {
  getPlans: () => api.get<SubscriptionPlan[]>('/subscriptions/plans'),
  getActive: () => api.get<ActiveSubscription>('/subscriptions/active'),
  subscribe: (planId: number) => api.post<ActiveSubscription>('/subscriptions', { plan_id: planId }),
  cancel: () => api.delete<void>('/subscriptions/active')
};
