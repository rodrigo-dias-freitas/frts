import { TestBed } from '@angular/core/testing';

import { Fundamentus } from './fundamentus';

describe('Fundamentus', () => {
  let service: Fundamentus;

  beforeEach(() => {
    TestBed.configureTestingModule({});
    service = TestBed.inject(Fundamentus);
  });

  it('should be created', () => {
    expect(service).toBeTruthy();
  });
});
