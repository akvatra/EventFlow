import { HttpClient } from '@angular/common/http';
import { computed, inject, Injectable, signal } from '@angular/core';
import { Observable, tap } from 'rxjs';
import { UserManager, WebStorageStateStore } from 'oidc-client-ts';

const TOKEN_KEY = 'eventflow.token';

interface JwtPayload {
  username: string;
  roles: string[];
  exp: number;
  email?: string;
  preferred_username?: string;
  realm_access?: { roles?: string[] };
}

const oidcManager = new UserManager({
  authority: 'http://localhost:8180/realms/eventflow',
  client_id: 'eventflow-front',
  redirect_uri: `${window.location.origin}/callback`,
  post_logout_redirect_uri: `${window.location.origin}/login`,
  response_type: 'code',
  scope: 'openid profile email',
  userStore: new WebStorageStateStore({ store: window.localStorage }),
});

/**
 * Gère le JWT : connexion via POST /api/login, stockage, décodage du contenu (email, rôles, expiration).
 * Le token est stocké dans localStorage : simple, mais lisible par tout script de la page (XSS).
 * Alternative plus sûre à discuter : cookie HttpOnly posé par l'API.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private readonly tokenSignal = signal<string | null>(this.readValidToken());

  readonly token = this.tokenSignal.asReadonly();
  readonly payload = computed(() => decode(this.tokenSignal()));
  readonly isAuthenticated = computed(() => this.payload() !== null);
  readonly email = computed(() => this.payload()?.username ?? null);
  readonly isAdmin = computed(() => this.payload()?.roles.includes('ROLE_ADMIN') ?? false);
  readonly isScanner = computed(
    () => this.isAdmin() || (this.payload()?.roles.includes('ROLE_SCANNER') ?? false),
  );

  login(email: string, password: string): Observable<{ token: string }> {
    return this.http
      .post<{ token: string }>('/api/login', { email, password })
      .pipe(tap(({ token }) => this.store(token)));
  }

  loginWithOidc(): void {
    void oidcManager.signinRedirect();
  }

  async completeOidcLogin(): Promise<void> {
    const user = await oidcManager.signinRedirectCallback();
    if (!user.access_token) {
      throw new Error('Le token Keycloak est absent.');
    }
    this.store(user.access_token);
  }

  logout(): void {
    localStorage.removeItem(TOKEN_KEY);
    this.tokenSignal.set(null);
  }

  private store(token: string): void {
    localStorage.setItem(TOKEN_KEY, token);
    this.tokenSignal.set(token);
  }

  private readValidToken(): string | null {
    const token = localStorage.getItem(TOKEN_KEY);
    return decode(token) ? token : null;
  }
}

/** Décode la partie centrale du JWT (sans vérifier la signature : c'est le rôle de l'API). */
function decode(token: string | null): JwtPayload | null {
  if (!token) {
    return null;
  }
  try {
    const base64 = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
    const payload = JSON.parse(atob(base64)) as JwtPayload;
    const isOidc = 'realm_access' in payload || 'preferred_username' in payload;
    const normalized: JwtPayload = isOidc
      ? {
          username: payload.preferred_username ?? payload.email ?? '',
          roles: [
            'ROLE_USER',
            ...(payload.realm_access?.roles ?? []).filter((role) => role.startsWith('ROLE_')),
          ],
          exp: payload.exp,
        }
      : payload;
    return normalized.exp * 1000 > Date.now() ? normalized : null;
  } catch {
    return null;
  }
}
