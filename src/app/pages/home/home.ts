import { Component } from '@angular/core';
import { Ativos } from "../../components/ativos/ativos";

@Component({
  selector: 'app-home',
  imports: [Ativos],
  templateUrl: './home.html',
  styleUrl: './home.scss'
})
export class Home {

}
