import { api } from '../core/api.js';

export const reviewApi = {
  today: () => api.get('/api/review/today'),
  deck: (query = {}) => api.get('/api/review/cards', { query }),
  answer: (questionId, known) => api.post('/api/review/answer', { questionId, known }),
  settings: (body) => api.put('/api/review/settings', body),
  remove: (questionId) => api.delete(`/api/review/items/${encodeURIComponent(questionId)}`),
};
