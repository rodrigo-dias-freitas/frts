import { HttpClient } from '@angular/common/http';
import { Injectable } from '@angular/core';
import { Observable } from 'rxjs';

export interface AtivoFundamentus {
  ticker: string;
  ativo: string;
  preco: number;
  variacao_diaria: number;
  receita_total: number | null;
  despesas_operacionais: number | null;
  margem_lucro_bruta: number | null;
  margem_lucro_liquida: number | null;
  retorno_sobre_ativo_roa: number | null;
  lucro_antes_imposto: number | null;
  lucro_liquido: number | null;
  lpa: number | null;
  lpa_5_anos: number | null;
  contas_a_receber_pct: number | null;
  ativo_total: number | null;
  passivo_total: number | null;
  retorno_sobre_patrimonio_roe: number | null;
  p_vp: number | null;
  liquidez_corrente: number | null;
  ifr: number | null;
}

@Injectable({
  providedIn: 'root'
})
export class Fundamentus {

  private apiUrl = 'https://frts.rodrigofreitas.dev.br/wordpress/wp-json/fundamentus/v1/dados';

  constructor(private http: HttpClient){}

  getDados(): Observable<AtivoFundamentus[]> {
    return this.http.get<AtivoFundamentus[]>(this.apiUrl);
  }
  
}
