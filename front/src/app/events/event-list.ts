import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { EventItem, EventService, RegistrationItem } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (notice()) {
      <p role="status">{{ notice() }}</p>
    }

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">
              {{ event.remainingPlaces }} place(s) restante(s) sur {{ event.capacity }}
              @if (event.price > 0) {
                · {{ (event.price / 100).toFixed(2) }} €
              }
            </p>
            @if (registrationFor(event.id); as registration) {
              @if (registration.status === 'paid') {
                <p>Payé · Inscrit</p>
                <button
                  type="button"
                  [disabled]="busyEventId() === event.id"
                  (click)="downloadTicket(registration)"
                >
                  Télécharger le billet
                </button>
              } @else if (registration.status === 'confirmed') {
                <p>Inscrit</p>
                <button
                  type="button"
                  [disabled]="busyEventId() === event.id"
                  (click)="downloadTicket(registration)"
                >
                  Télécharger le billet
                </button>
              } @else {
                <p>{{ registration.status === 'pending' ? 'Paiement en attente' : 'Inscrit' }}</p>
                <button
                  type="button"
                  [disabled]="busyEventId() === event.id"
                  (click)="cancel(registration)"
                >
                  Annuler
                </button>
              }
            } @else if (event.remainingPlaces === 0) {
              <p>Complet</p>
            } @else {
              <button
                type="button"
                [disabled]="busyEventId() === event.id"
                (click)="register(event)"
              >
                {{ event.price > 0 ? 'Réserver et payer' : "S'inscrire" }}
              </button>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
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
