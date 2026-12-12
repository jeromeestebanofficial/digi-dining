// Form validation helper functions

export const required = (value: unknown) =>
  value !== undefined && value !== null && value !== '' ? null : 'This field is required.';

export const email = (value: string) =>
  /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? null : 'Enter a valid email address.';

export const minLength =
  (min: number) =>
  (value: string): string | null =>
    value.length >= min ? null : `Must be at least ${min} characters.`;

export const maxLength =
  (max: number) =>
  (value: string): string | null =>
    value.length <= max ? null : `Must be no more than ${max} characters.`;

export const positiveNumber = (value: number) =>
  value > 0 ? null : 'Must be a positive number.';
