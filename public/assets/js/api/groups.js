import { api } from '../core/api.js';

const path = (id) => `/api/study-groups/${encodeURIComponent(id)}`;

export const groupsApi = {
  mine: () => api.get('/api/study-groups'),
  create: (name) => api.post('/api/study-groups', { name }),
  join: (code) => api.post('/api/study-groups/join', { code }),
  show: (id) => api.get(path(id)),
  leave: (id) => api.post(`${path(id)}/leave`),
  delete: (id) => api.delete(path(id)),
  removeMember: (id, userId) => api.delete(`${path(id)}/members/${encodeURIComponent(userId)}`),
  addQuiz: (id, quizId) => api.post(`${path(id)}/quizzes`, { quizId }),
  removeQuiz: (id, quizId) => api.delete(`${path(id)}/quizzes/${encodeURIComponent(quizId)}`),
  weekly: () => api.get('/api/weekly-challenge'),
  search: (q) => api.get('/api/search', { query: { q } }),
};
