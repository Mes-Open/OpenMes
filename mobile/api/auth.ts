import { api, ApiError } from './client';
import type { ApiEnvelope, LoginResponse, User } from '@/types/api';

/** The second sign-in step, when the account has two-factor authentication on. */
export type SecondFactor = { code: string } | { recovery_code: string };

export const login = (
  username: string,
  password: string,
  baseUrlOverride?: string,
  secondFactor?: SecondFactor,
): Promise<LoginResponse> =>
  api
    .post<ApiEnvelope<LoginResponse>>(
      '/api/auth/login',
      { username, password, ...secondFactor },
      { unauthenticated: true, baseUrlOverride },
    )
    .then((r) => r.data.data);

/** The server answers a password without the code this way: ask for the code, sign in again. */
export const needsSecondFactor = (error: unknown): boolean =>
  error instanceof ApiError &&
  error.status === 422 &&
  (error.payload as { two_factor_required?: boolean } | null)?.two_factor_required === true;

export const logout = (): Promise<void> =>
  api.post('/api/auth/logout').then(() => undefined);

export const refresh = (): Promise<{ token: string }> =>
  api.post<ApiEnvelope<{ token: string }>>('/api/auth/refresh').then((r) => r.data.data);

export const me = (): Promise<User> =>
  api.get<ApiEnvelope<User>>('/api/auth/me').then((r) => r.data.data);

export const changePassword = (currentPassword: string, newPassword: string): Promise<void> =>
  api
    .post('/api/auth/change-password', {
      current_password: currentPassword,
      new_password: newPassword,
      new_password_confirmation: newPassword,
    })
    .then(() => undefined);

export const health = (
  baseUrlOverride?: string,
): Promise<{ status: string; timestamp?: string }> =>
  api
    .get<{ status: string; timestamp?: string }>('/api/health', {
      unauthenticated: true,
      baseUrlOverride,
    })
    .then((r) => r.data);
