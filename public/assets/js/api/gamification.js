import { api } from '../core/api.js';

export const gamificationApi = {
  overview: () => api.get('/api/gamification'),
  badges: () => api.get('/api/gamification/badges'),
  xp: (page = 1, pageSize = 25) => api.get('/api/gamification/xp', { query: { page, pageSize } }),
  leaderboard: (period = 'week') => api.get('/api/leaderboard', { query: { period } }),
  creators: () => api.get('/api/leaderboard/creators'),
  challenges: () => api.get('/api/challenges'),
  challenge: (id) => api.get(`/api/challenges/${encodeURIComponent(id)}`),
  join: (id) => api.post(`/api/challenges/${encodeURIComponent(id)}/join`, {}),
};
