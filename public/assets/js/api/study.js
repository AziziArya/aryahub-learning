import { api } from '../core/api.js';

export const studyApi = {
  state: () => api.get('/api/study'),
  saveSettings: (body) => api.put('/api/study/settings', body),
  start: (body) => api.post('/api/study/sessions', body),
  summary: (id) => api.get(`/api/study/sessions/${encodeURIComponent(id)}/summary`),
  reflect: (id, reflection) => api.put(`/api/study/sessions/${encodeURIComponent(id)}/reflection`, { reflection }),
};
