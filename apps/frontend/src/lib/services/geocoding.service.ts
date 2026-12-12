import { api } from './api';

export type ReverseGeocodeResult = {
  address: string | null;
  city: string | null;
  country: string | null;
  latitude: number;
  longitude: number;
};

export const geocodingService = {
  reverse: (latitude: number, longitude: number) =>
    api.get<{ data: ReverseGeocodeResult }>(
      `/v1/geocoding/reverse?lat=${encodeURIComponent(latitude)}&lng=${encodeURIComponent(longitude)}`,
    ),
};
