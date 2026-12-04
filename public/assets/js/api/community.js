import { api } from '../core/api.js';

export const communityApi = {
  published: (query = {}) => api.get('/api/quizzes', { query: { type: 'community', ...query } }),
  mine: () => api.get('/api/my/quizzes'),
  showMine: (id) => api.get(`/api/my/quizzes/${encodeURIComponent(id)}`),
  submit: (id) => api.post(`/api/my/quizzes/${encodeURIComponent(id)}/submit-for-review`, {}),
  withdraw: (id) => api.post(`/api/my/quizzes/${encodeURIComponent(id)}/withdraw`, {}),
  archive: (id) => api.post(`/api/my/quizzes/${encodeURIComponent(id)}/archive`, {}),
  rate: (id, rating, feedback = null) => api.post(`/api/quizzes/${encodeURIComponent(id)}/rating`, { rating, feedback }),
  report: (id, reason, description = null) => api.post(`/api/quizzes/${encodeURIComponent(id)}/reports`, { reason, description }),
  creator: (id) => api.get(`/api/creators/${encodeURIComponent(id)}`),
};
