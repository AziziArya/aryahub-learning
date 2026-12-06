import { api } from '../core/api.js';

export const suggestionsApi = {
  mine: () => api.get('/api/suggestions'),
  create: (body) => api.post('/api/suggestions', body),
};
