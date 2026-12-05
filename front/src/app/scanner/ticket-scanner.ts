import { DatePipe } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, OnDestroy, ViewChild, inject, signal } from '@angular/core';
import { BrowserMultiFormatReader, IScannerControls } from '@zxing/browser';
import { finalize } from 'rxjs';

interface ScanResult {
  status: 'valid' | 'already_used' | 'unknown';
  scannedAt: string | null;
}

@Component({
  selector: 'app-ticket-scanner',
  imports: [DatePipe],
  template: `
    <section class="scanner-page">
      <header class="scanner-heading">
        <p class="eyebrow"><span class="eyebrow-dot"></span> Équipe événementielle</p>
        <h1>Contrôle des billets</h1>
        <p class="page-intro">Scannez le QR code du billet pour vérifier son accès.</p>
      </header>

      <div class="scanner-panel">
        <div class="scanner-view" [class.scanner-view-active]="cameraActive()">
          <video #preview autoplay muted playsinline [hidden]="!cameraActive()"></video>
          @if (!cameraActive()) {
            <div class="camera-placeholder">
              <span class="camera-icon" aria-hidden="true">▦</span>
              <strong>Prêt à scanner</strong>
              <span>Positionnez le QR code dans le cadre de la caméra.</span>
            </div>
          }
          @if (cameraActive()) {
            <span class="scanner-frame" aria-hidden="true"></span>
          }
        </div>

        @if (cameraError()) {
          <p class="error-message" role="alert">{{ cameraError() }}</p>
        }

        <div class="scanner-actions">
          @if (cameraActive()) {
            <button class="button button-quiet" type="button" (click)="stopCamera()">
              Fermer la caméra
            </button>
          } @else {
            <button
              class="button button-primary"
              type="button"
              [disabled]="requesting()"
              (click)="startCamera()"
            >
              {{ result() ? 'Scanner un autre billet' : 'Ouvrir la caméra' }}
            </button>
          }
        </div>

        @if (result(); as scanResult) {
          <div
            class="scan-result"
            [class.scan-valid]="scanResult.status === 'valid'"
            [class.scan-used]="scanResult.status === 'already_used'"
            [class.scan-unknown]="scanResult.status === 'unknown'"
            role="status"
          >
            <strong>
              @switch (scanResult.status) {
                @case ('valid') {
                  Billet valide
                }
                @case ('already_used') {
                  Billet déjà utilisé
                }
                @default {
                  Billet inconnu
                }
              }
            </strong>
            @if (scanResult.scannedAt) {
              <span>
                Premier scan :
                {{ scanResult.scannedAt | date: 'd MMMM y, HH:mm' : undefined : 'fr-FR' }}
              </span>
            } @else if (scanResult.status === 'unknown') {
              <span>Ce billet est invalide ou ne donne pas accès à cet événement.</span>
            }
          </div>
        }

        @if (scanError()) {
          <p class="error-message" role="alert">{{ scanError() }}</p>
        }

        <form class="manual-scan" (submit)="submitManual($event, tokenInput.value)">
          <label for="ticket-token">Saisir le code du billet</label>
          <div class="manual-scan-row">
            <input
              #tokenInput
              id="ticket-token"
              type="text"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              placeholder="Code QR"
              [disabled]="requesting()"
            />
            <button class="button button-secondary" type="submit" [disabled]="requesting()">
              {{ requesting() ? 'Vérification…' : 'Vérifier' }}
            </button>
          </div>
          <p class="muted">Utilisez la saisie manuelle si la caméra n’est pas disponible.</p>
        </form>
      </div>
    </section>
  `,
})
export class TicketScanner implements OnDestroy {
  @ViewChild('preview') private readonly preview?: ElementRef<HTMLVideoElement>;

  protected readonly cameraActive = signal(false);
  protected readonly cameraError = signal<string | null>(null);
  protected readonly scanError = signal<string | null>(null);
  protected readonly result = signal<ScanResult | null>(null);
  protected readonly requesting = signal(false);

  private readonly http = inject(HttpClient);
  private readonly reader = new BrowserMultiFormatReader();
  private controls: IScannerControls | null = null;
  private handlingResult = false;
  private destroyed = false;

  async startCamera(): Promise<void> {
    this.cameraError.set(null);
    this.scanError.set(null);
    this.result.set(null);
    this.handlingResult = false;

    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      this.cameraError.set('La caméra nécessite HTTPS ou une adresse localhost sécurisée.');
      return;
    }

    const video = this.preview?.nativeElement;
    if (!video) {
      this.cameraError.set('La caméra ne peut pas être initialisée. Rechargez la page.');
      return;
    }

    this.cameraActive.set(true);
    try {
      const controls = await this.reader.decodeFromConstraints(
        { audio: false, video: { facingMode: { ideal: 'environment' } } },
        video,
        (result, _error, scannerControls) => {
          if (!result || this.handlingResult) {
            return;
          }

          this.handlingResult = true;
          scannerControls.stop();
          this.controls = null;
          this.cameraActive.set(false);
          this.checkTicket(result.getText());
        },
      );
      this.controls = controls;
      if (this.handlingResult || !this.cameraActive() || this.destroyed) {
        controls.stop();
        this.controls = null;
      }
    } catch (error) {
      this.cameraActive.set(false);
      this.cameraError.set(
        error instanceof DOMException && error.name === 'NotAllowedError'
          ? 'Autorisez l’accès à la caméra dans les réglages de votre navigateur.'
          : 'Impossible d’ouvrir la caméra. Vérifiez qu’elle est disponible et réessayez.',
      );
    }
  }

  protected stopCamera(): void {
    this.controls?.stop();
    this.controls = null;
    this.cameraActive.set(false);
  }

  protected submitManual(event: Event, token: string): void {
    event.preventDefault();
    this.checkTicket(token);
  }

  ngOnDestroy(): void {
    this.destroyed = true;
    this.stopCamera();
  }

  private checkTicket(token: string): void {
    const normalizedToken = token.trim();
    if (!normalizedToken || this.requesting()) {
      return;
    }

    this.requesting.set(true);
    this.scanError.set(null);
    this.result.set(null);
    this.http
      .post<ScanResult>('/api/tickets/scan', { token: normalizedToken })
      .pipe(finalize(() => this.requesting.set(false)))
      .subscribe({
        next: (result) => this.result.set(result),
        error: (error: HttpErrorResponse) => {
          this.scanError.set(
            error.status === 0
              ? 'Impossible de joindre le serveur. Vérifiez votre connexion et réessayez.'
              : 'La vérification du billet a échoué. Réessayez.',
          );
        },
      });
  }
}
