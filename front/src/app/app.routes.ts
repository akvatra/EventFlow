import { Routes } from '@angular/router';
import { authGuard, scannerGuard } from './core/auth.guard';
import { EventList } from './events/event-list';
import { Login } from './login/login';

export const routes: Routes = [
  { path: 'login', component: Login, title: 'Connexion · EventFlow' },
  {
    path: 'callback',
    loadComponent: () => import('./core/oidc-callback').then((module) => module.default),
    title: 'Connexion · EventFlow',
  },
  {
    path: 'events',
    component: EventList,
    canActivate: [authGuard],
    title: 'Événements · EventFlow',
  },
  {
    path: 'control',
    loadComponent: () => import('./scanner/ticket-scanner').then((module) => module.TicketScanner),
    canActivate: [authGuard, scannerGuard],
    title: 'Contrôle des billets · EventFlow',
  },
  { path: '', pathMatch: 'full', redirectTo: 'events' },
  { path: '**', redirectTo: 'events' },
];
