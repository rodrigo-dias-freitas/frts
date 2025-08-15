import { ComponentFixture, TestBed } from '@angular/core/testing';

import { Fundamentus } from './ativos';

describe('Fundamentus', () => {
  let component: Fundamentus;
  let fixture: ComponentFixture<Fundamentus>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [Fundamentus]
    })
    .compileComponents();

    fixture = TestBed.createComponent(Fundamentus);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
