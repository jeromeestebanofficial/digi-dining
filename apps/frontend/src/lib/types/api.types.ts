// Common API response envelope types (matching Laravel's standard responses)

export interface ApiResponse<T> {
  data: T;
  message?: string;
}

export interface PaginatedResponse<T> {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
  links: {
    first: string;
    last: string;
    prev: string | null;
    next: string | null;
  };
}

export interface ApiError {
  message: string;
  errors?: Record<string, string[]>; // Laravel validation errors
}

// Subscription plan types
export interface SubscriptionPlan {
  id: number;
  name: string;
  price: number;
  billing_cycle: 'monthly' | 'yearly';
  features: string[];
  max_branches: number;
}

export interface ActiveSubscription {
  id: number;
  plan: SubscriptionPlan;
  status: 'active' | 'cancelled' | 'past_due';
  current_period_end: string;
}
