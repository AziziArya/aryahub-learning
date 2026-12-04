import { api } from '../core/api.js';

export const academicApi = {
  dashboard: () => api.get('/api/dashboard'),
  subjects: () => api.get('/api/subjects'),
  assignments: (query = {}) => api.get('/api/assignments', { query }),
  assignment: (id) => api.get(`/api/assignments/${encodeURIComponent(id)}`),
  setAssignmentState: (id, status) => api.put(`/api/assignments/${encodeURIComponent(id)}/state`, { status }),
  exams: (query = {}) => api.get('/api/exams', { query }),
  exam: (id) => api.get(`/api/exams/${encodeURIComponent(id)}`),
  resources: (query = {}) => api.get('/api/resources', { query }),
  resource: (id) => api.get(`/api/resources/${encodeURIComponent(id)}`),
};
