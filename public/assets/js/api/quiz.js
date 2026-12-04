import { api } from '../core/api.js';

export const quizApi = {
  list: (query = {}) => api.get('/api/quizzes', { query }),
  detail: (id) => api.get(`/api/quizzes/${encodeURIComponent(id)}`),
  history: (id) => api.get(`/api/quizzes/${encodeURIComponent(id)}/attempts`),
  start: (id) => api.post(`/api/quizzes/${encodeURIComponent(id)}/attempts`),
  attempt: (id) => api.get(`/api/attempts/${encodeURIComponent(id)}`),
  saveAnswer: (attemptId, questionId, answer) => api.put(
    `/api/attempts/${encodeURIComponent(attemptId)}/answers/${encodeURIComponent(questionId)}`,
    { answer }
  ),
  submit: (attemptId, answers = null) => api.post(
    `/api/attempts/${encodeURIComponent(attemptId)}/submit`,
    answers === null ? {} : { answers }
  ),
  result: (id) => api.get(`/api/attempts/${encodeURIComponent(id)}/result`),
  abandon: (id) => api.post(`/api/attempts/${encodeURIComponent(id)}/abandon`),
};
