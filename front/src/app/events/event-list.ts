import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { EventItem, EventService, RegistrationItem } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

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
              <p>Inscrit</p>
              <button
                type="button"
                [disabled]="busyEventId() === event.id"
                (click)="cancel(registration)"
              >
                Annuler
              </button>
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
  protected readonly busyEventId = signal<number | null>(null);
  private readonly eventService = inject(EventService);

  constructor() {
    this.reload();
  }

  protected registrationFor(eventId: number): RegistrationItem | undefined {
    return this.registrations().find((registration) => registration.eventId === eventId);
  }

  protected register(event: EventItem): void {
    this.busyEventId.set(event.id);
    this.error.set(null);
    this.eventService.register(event.id).subscribe({
      next: (registration) => {
        this.registrations.update((items) => [...items, registration]);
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
      next: () => this.reload(),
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
