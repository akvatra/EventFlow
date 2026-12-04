import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';

/** Forme d'un Event renvoyé par l'API (voir api/src/Entity/Event.php). */
export interface EventItem {
  id: number;
  title: string;
  description: string | null;
  startsAt: string;
  location: string;
  capacity: number;
  remainingPlaces: number;
  price: number;
}

export interface RegistrationItem {
  id: number;
  eventId: number;
  eventTitle: string;
  status: string;
  createdAt: string;
}

export interface RegistrationResponse extends RegistrationItem {
  checkoutUrl: string | null;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events')
      .pipe(map((collection) => collection.member));
  }

  myRegistrations(): Observable<RegistrationItem[]> {
    return this.http.get<RegistrationItem[]>('/api/me/registrations');
  }

  register(eventId: number): Observable<RegistrationResponse> {
    return this.http.post<RegistrationResponse>(`/api/events/${eventId}/registrations`, {});
  }

  cancel(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/registrations/${registrationId}`);
  }

  downloadTicket(registrationId: number): Observable<Blob> {
    return this.http.get(`/api/registrations/${registrationId}/ticket`, { responseType: 'blob' });
  }
}
