import { Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../core/auth.service';

@Component({
  selector: 'app-login',
  imports: [ReactiveFormsModule],
  template: `
    <section class="login-layout">
      <div class="login-welcome">
        <p class="eyebrow"><span class="eyebrow-dot"></span> Votre prochaine expérience</p>
        <h1>Les sorties qui vous ressemblent.</h1>
        <p>
          Retrouvez les événements à venir, gérez vos réservations et gardez vos billets à portée de
          main.
        </p>
        <div class="login-decoration" aria-hidden="true">
          <span class="decoration-orbit orbit-one"></span>
          <span class="decoration-orbit orbit-two"></span>
          <span class="decoration-star">✳</span>
          <span class="decoration-caption">De belles histoires<br />commencent ici.</span>
        </div>
      </div>
      <form [formGroup]="form" (ngSubmit)="submit()" class="login-form">
        <div class="login-form-heading">
          <span class="login-icon" aria-hidden="true">↗</span>
          <p class="eyebrow">Ravi de vous revoir</p>
          <h2>Connexion</h2>
          <p class="muted">Connectez-vous pour découvrir les prochains événements.</p>
        </div>

        <label for="email">Adresse e-mail</label>
        <input
          id="email"
          type="email"
          formControlName="email"
          autocomplete="username"
          placeholder="vous@exemple.fr"
        />

        <label for="password">Mot de passe</label>
        <input
          id="password"
          type="password"
          formControlName="password"
          autocomplete="current-password"
          placeholder="Votre mot de passe"
        />

        @if (error()) {
          <p class="error-message" role="alert">{{ error() }}</p>
        }

        <button
          class="button button-primary button-full login-submit"
          type="submit"
          [disabled]="form.invalid || loading()"
        >
          {{ loading() ? 'Connexion…' : 'Se connecter' }}
          @if (!loading()) {
            <span aria-hidden="true">→</span>
          }
        </button>
        <button class="button button-secondary button-full" type="button" (click)="loginWithOidc()">
          Se connecter avec Keycloak
        </button>
        @if (oidcUnavailable()) {
          <p class="error-message" role="alert">
            Le service d’authentification Keycloak est indisponible. Réessayez plus tard.
          </p>
        }
        @if (oidcError()) {
          <p class="error-message" role="alert">
            La connexion Keycloak a échoué. Vérifiez le client OIDC, puis réessayez.
          </p>
        }
        <div class="demo-hint">
          <strong>Pour essayer EventFlow</strong>
          <p>
            Comptes de démo : user&#64;eventflow.test, admin&#64;eventflow.test,
            scanner&#64;eventflow.test<br />
            Mot de passe : <code>password</code>
          </p>
        </div>
      </form>
    </section>
  `,
})
export class Login {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);

  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly oidcUnavailable = signal(
    this.route.snapshot.queryParamMap.has('oidcUnavailable'),
  );
  protected readonly oidcError = signal(this.route.snapshot.queryParamMap.has('oidcError'));
  protected readonly form = inject(FormBuilder).nonNullable.group({
    email: ['user@eventflow.test', [Validators.required, Validators.email]],
    password: ['', Validators.required],
  });

  submit(): void {
    const { email, password } = this.form.getRawValue();
    this.loading.set(true);
    this.error.set(null);

    this.auth.login(email, password).subscribe({
      next: () => {
        const returnUrl = this.route.snapshot.queryParamMap.get('returnUrl') ?? '/events';
        this.router.navigateByUrl(returnUrl);
      },
      error: (err: { status?: number }) => {
        this.loading.set(false);
        this.error.set(err.status === 401 ? 'Identifiants invalides.' : 'API injoignable.');
      },
    });
  }

  protected loginWithOidc(): void {
    this.oidcUnavailable.set(false);
    this.oidcError.set(false);
    this.auth.loginWithOidc();
  }
}
