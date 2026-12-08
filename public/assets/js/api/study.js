import { api } from '../core/api.js';

export const studyApi = {
  state: () => api.get('/api/study'),
  saveSettings: (body) => api.put('/api/study/settings', body),
  start: (body) => api.post('/api/study/sessions', body),
  summary: (id) => api.get(`/api/study/sessions/${encodeURIComponent(id)}/summary`),
  progress: () => api.get('/api/study/progress'),
  presence: () => api.post('/api/study/presence', {}),
  garden: () => api.get('/api/study/garden'),
  mixes: () => api.get('/api/study/mixes'),
  saveMix: (name, levels) => api.put('/api/study/mixes', { name, levels }),
  deleteMix: (id) => api.delete(`/api/study/mixes/${encodeURIComponent(id)}`),
  reflect: (id, reflection) => api.put(`/api/study/sessions/${encodeURIComponent(id)}/reflection`, { reflection }),
};
