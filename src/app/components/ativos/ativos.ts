import { CommonModule } from '@angular/common';
import { Component, OnInit } from '@angular/core';
import { AtivoFundamentus, Fundamentus } from '../../services/fundamentus';

@Component({
  selector: 'app-ativos',
  imports: [CommonModule],
  templateUrl: './ativos.html',
  styleUrl: './ativos.scss'
})
export class Ativos implements OnInit {

  dados: AtivoFundamentus[] = [];
  loading = true;

  constructor(private fundamentus: Fundamentus){}

  ngOnInit(): void {
    this.fundamentus.getDados().subscribe({
      next: (res) => {
        this.dados = res;
        this.loading = false;
      },
      error: (err) => {
        console.error(err);
        this.loading = false;
      }
    })
    
  }
}
