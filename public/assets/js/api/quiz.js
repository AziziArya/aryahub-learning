import { api } from '../core/api.js';

export const quizApi = {
  list: (query = {}) => api.get('/api/quizzes', { query }),
  detail: (id) => api.get(`/api/quizzes/${encodeURIComponent(id)}`),
  history: (id) => api.get(`/api/quizzes/${encodeURIComponent(id)}/attempts`),
  start: (id) => api.post(`/api/quizzes/${encodeURIComponent(id)}/attempts`),
  attempt: (id) => api.get(`/api/attempts/${encodeURIComponent(id)}`),
  // visibleMs (optional): milliseconds the question was on screen since its previous save, for research only.
  saveAnswer: (attemptId, questionId, answer, visibleMs = null) => api.put(
    `/api/attempts/${encodeURIComponent(attemptId)}/answers/${encodeURIComponent(questionId)}`,
    visibleMs === null ? { answer } : { answer, visibleMs }
  ),
  submit: (attemptId, answers = null) => api.post(
    `/api/attempts/${encodeURIComponent(attemptId)}/submit`,
    answers === null ? {} : { answers }
  ),
  result: (id) => api.get(`/api/attempts/${encodeURIComponent(id)}/result`),
  aiInfo: () => api.get('/api/quiz-ai/info'),
  aiCheck: (text) => api.post('/api/quiz-ai/check', { text }),
  aiSave: (body) => api.post('/api/quiz-ai/save', body),
  report: (id, reason) => api.post(`/api/quizzes/${encodeURIComponent(id)}/reports`, { reason }),
  abandon: (id) => api.post(`/api/attempts/${encodeURIComponent(id)}/abandon`),
};
