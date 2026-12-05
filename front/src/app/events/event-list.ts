import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { EventItem, EventService, RegistrationItem } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <section class="page-heading">
      <div>
        <p class="eyebrow"><span class="eyebrow-dot"></span> Vivez quelque chose de nouveau</p>
        <h1>Les bons moments <span>commencent ici.</span></h1>
        <p class="page-intro">
          Découvrez les événements près de chez vous et réservez votre prochaine sortie.
        </p>
      </div>
      @if (events(); as eventItems) {
        <div class="event-count">
          <strong>{{ eventItems.length }}</strong>
          <span>{{ eventItems.length > 1 ? 'événements' : 'événement' }} à découvrir</span>
        </div>
      }
    </section>

    @if (notice()) {
      <p class="notice" role="status"><span aria-hidden="true">✓</span> {{ notice() }}</p>
    }

    @if (error()) {
      <p class="error-message" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p class="loading-state">Les événements arrivent…</p>
    } @else {
      <ul class="event-grid">
        @for (event of events(); track event.id) {
          <li class="event-card">
            <div class="event-card-top">
              <span class="event-date">{{
                event.startsAt | date: 'dd' : undefined : 'fr-FR'
              }}</span>
              <div class="event-date-detail">
                <span>{{ event.startsAt | date: 'MMMM' : undefined : 'fr-FR' }}</span>
                <span>{{ event.startsAt | date: 'EEEE, y' : undefined : 'fr-FR' }}</span>
                <span>{{ event.startsAt | date: 'HH:mm' : undefined : 'fr-FR' }}</span>
              </div>
              <span class="event-price">
                {{ event.price > 0 ? (event.price / 100).toFixed(2) + ' €' : 'Gratuit' }}
              </span>
            </div>
            <div class="event-card-content">
              <p class="event-location"><span aria-hidden="true">⌖</span> {{ event.location }}</p>
              <h2>{{ event.title }}</h2>
              @if (event.description) {
                <p class="event-description">{{ event.description }}</p>
              }
              <p class="event-capacity">
                <span class="capacity-dot"></span>
                {{ event.remainingPlaces }} place(s) restante(s) sur {{ event.capacity }}
              </p>
              @if (registrationFor(event.id); as registration) {
                @if (registration.status === 'paid') {
                  <p class="registration-status status-success">Payé · Inscrit</p>
                  <button
                    class="button button-secondary button-full"
                    type="button"
                    [disabled]="busyEventId() === event.id"
                    (click)="downloadTicket(registration)"
                  >
                    Télécharger le billet
                  </button>
                } @else if (registration.status === 'confirmed') {
                  <p class="registration-status status-success">Inscrit</p>
                  <button
                    class="button button-secondary button-full"
                    type="button"
                    [disabled]="busyEventId() === event.id"
                    (click)="downloadTicket(registration)"
                  >
                    Télécharger le billet
                  </button>
                } @else {
                  <p class="registration-status status-pending">
                    {{ registration.status === 'pending' ? 'Paiement en attente' : 'Inscrit' }}
                  </p>
                  <button
                    class="button button-quiet button-full"
                    type="button"
                    [disabled]="busyEventId() === event.id"
                    (click)="cancel(registration)"
                  >
                    Annuler
                  </button>
                }
              } @else if (event.remainingPlaces === 0) {
                <p class="registration-status status-pending">Complet</p>
              } @else {
                <button
                  class="button button-primary button-full"
                  type="button"
                  [disabled]="busyEventId() === event.id"
                  (click)="register(event)"
                >
                  {{ event.price > 0 ? 'Réserver une place' : "S'inscrire à l'événement" }}
                  <span aria-hidden="true">→</span>
                </button>
              }
            </div>
          </li>
        } @empty {
          <li class="empty-state">
            <span class="empty-icon" aria-hidden="true">✦</span>
            <h2>Un peu de patience…</h2>
            <p>Il n’y a pas encore d’événements à afficher. Revenez bientôt !</p>
          </li>
        }
      </ul>
    }
  `,
})
export class EventList {
  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly registrations = signal<RegistrationItem[]>([]);
  protected readonly error = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly busyEventId = signal<number | null>(null);
  private readonly eventService = inject(EventService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);

  constructor() {
    this.reload();
    this.route.queryParamMap.subscribe((params) => {
      const checkout = params.get('checkout');
      if ('success' === checkout) {
        this.notice.set('Paiement transmis. La confirmation est effectuée par Stripe.');
      } else if ('cancelled' === checkout) {
        this.notice.set(
          'Paiement annulé. La réservation reste en attente : annulez-la pour libérer la place.',
        );
      } else {
        return;
      }

      void this.router.navigate([], {
        relativeTo: this.route,
        queryParams: { checkout: null, session_id: null, registrationId: null },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      });
    });
  }

  protected registrationFor(eventId: number): RegistrationItem | undefined {
    return this.registrations().find((registration) => registration.eventId === eventId);
  }

  protected register(event: EventItem): void {
    this.busyEventId.set(event.id);
    this.error.set(null);
    this.eventService.register(event.id).subscribe({
      next: (registration) => {
        if (registration.checkoutUrl) {
          window.location.assign(registration.checkoutUrl);
          return;
        }
        this.registrations.update((items) => [...items, registration]);
        this.notice.set('Inscription confirmée.');
        this.reload();
      },
      error: (error: HttpErrorResponse) => this.showError(error),
      complete: () => this.busyEventId.set(null),
    });
  }

  protected cancel(registration: RegistrationItem): void {
    this.busyEventId.set(registration.eventId);
    this.error.set(null);
    this.eventService.cancel(registration.id).subscribe({
      next: () => {
        this.notice.set('Réservation annulée et place libérée.');
        this.reload();
      },
      error: (error: HttpErrorResponse) => this.showError(error),
      complete: () => this.busyEventId.set(null),
    });
  }

  protected downloadTicket(registration: RegistrationItem): void {
    this.busyEventId.set(registration.eventId);
    this.error.set(null);
    this.eventService.downloadTicket(registration.id).subscribe({
      next: (pdf) => {
        const url = URL.createObjectURL(pdf);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'billet-eventflow.pdf';
        document.body.append(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 0);
      },
      error: (error: HttpErrorResponse) => this.showError(error),
      complete: () => this.busyEventId.set(null),
    });
  }

  private reload(): void {
    this.eventService.list().subscribe({
      next: (events) => this.events.set(events),
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
    this.eventService.myRegistrations().subscribe({
      next: (registrations) => this.registrations.set(registrations),
      error: () => this.error.set('Impossible de charger vos inscriptions.'),
    });
  }

  private showError(error: HttpErrorResponse): void {
    this.busyEventId.set(null);
    this.error.set(error.error?.detail ?? error.error?.message ?? "L'opération a échoué.");
  }
}
