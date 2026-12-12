// User profile types (extended beyond auth credentials)

export interface UserProfile {
  id: number;
  name: string;
  email: string;
  phone?: string;
  avatar_url?: string;
  timezone: string;
  locale: string;
}
