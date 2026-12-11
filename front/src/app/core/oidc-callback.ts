import { Component, inject, OnInit } from '@angular/core';
import { Router } from '@angular/router';
import { AuthService } from './auth.service';

@Component({
  template: `<p role="status">Connexion à Keycloak en cours…</p>`,
})
export default class OidcCallback implements OnInit {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);

  async ngOnInit(): Promise<void> {
    try {
      await this.auth.completeOidcLogin();
      await this.router.navigateByUrl('/events');
    } catch {
      await this.router.navigate(['/login'], {
        queryParams: { oidcUnavailable: '1' },
      });
    }
  }
}
