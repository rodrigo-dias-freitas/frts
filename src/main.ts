import { bootstrapApplication } from '@angular/platform-browser';
import { appConfig } from './app/app.config';
import { App } from './app/app';
import { provideHttpClient } from '@angular/common/http';
import { provideRouter } from '@angular/router';
import { Home } from './app/pages/home/home';
import { Ativos } from './app/components/ativos/ativos';

bootstrapApplication(App, {
  providers: [
    provideHttpClient(),
    provideRouter([
      { path: '', component: Home },
      { path: 'ativo', component: Ativos }
    ])
  ]
})
  .catch((err) => console.error(err));
