import { api } from '../core/api.js';

export const workspaceApi = {
  tasks: (query = {}) => api.get('/api/workspace/tasks', { query }),
  createTask: (body) => api.post('/api/workspace/tasks', body),
  taskFromSource: (body) => api.post('/api/workspace/tasks/from-source', body),
  updateTask: (id, body) => api.patch(`/api/workspace/tasks/${encodeURIComponent(id)}`, body),
  deleteTask: (id) => api.delete(`/api/workspace/tasks/${encodeURIComponent(id)}`),

  planner: (from, to) => api.get('/api/workspace/planner', { query: { from, to } }),
  plannerDraft: () => api.get('/api/workspace/planner/draft'),
  reminders: () => api.get('/api/workspace/planner/reminders'),
  plannerSettings: (body) => api.put('/api/workspace/planner/settings', body),
  templates: () => api.get('/api/workspace/planner/templates'),
  addTemplate: (body) => api.post('/api/workspace/planner/templates', body),
  deleteTemplate: (id) => api.delete(`/api/workspace/planner/templates/${encodeURIComponent(id)}`),

  notes: (query = {}) => api.get('/api/workspace/notes', { query }),
  createNote: (body) => api.post('/api/workspace/notes', body),
  note: (id) => api.get(`/api/workspace/notes/${encodeURIComponent(id)}`),
  updateNote: (id, body) => api.patch(`/api/workspace/notes/${encodeURIComponent(id)}`, body),
  deleteNote: (id) => api.delete(`/api/workspace/notes/${encodeURIComponent(id)}`),

  goals: (query = {}) => api.get('/api/workspace/goals', { query }),
  createGoal: (body) => api.post('/api/workspace/goals', body),
  updateGoal: (id, body) => api.patch(`/api/workspace/goals/${encodeURIComponent(id)}`, body),
  deleteGoal: (id) => api.delete(`/api/workspace/goals/${encodeURIComponent(id)}`),

  focus: (query = {}) => api.get('/api/workspace/focus', { query }),
  currentFocus: () => api.get('/api/workspace/focus/current'),
  startFocus: (body) => api.post('/api/workspace/focus', body),
  focusAction: (id, action) => api.post(`/api/workspace/focus/${encodeURIComponent(id)}/${action}`),
  progress: (days = 7) => api.get('/api/workspace/progress', { query: { days } }),
};
