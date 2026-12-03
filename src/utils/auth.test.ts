import test from 'node:test';
import assert from 'node:assert/strict';
import {
  ROLE_CHR_PERSONNEL,
  ROLE_BIDDER,
  normalizeUserRole,
  normalizeSafeUser,
  getDefaultRouteForRole,
  getRoleDisplayLabel,
  isRouteAllowedForRole,
  validateLoginFormInput,
} from './auth.js';

test('normalizeUserRole accepts strictly chr_personnel and bidder only', () => {
  assert.equal(normalizeUserRole('chr_personnel'), ROLE_CHR_PERSONNEL);
  assert.equal(normalizeUserRole('  CHR_PERSONNEL '), ROLE_CHR_PERSONNEL);
  assert.equal(normalizeUserRole('bidder'), ROLE_BIDDER);
  assert.equal(normalizeUserRole('BIDDER'), ROLE_BIDDER);

  // Reject unsupported/non-existent roles such as admin
  assert.equal(normalizeUserRole('admin'), null);
  assert.equal(normalizeUserRole('superadmin'), null);
  assert.equal(normalizeUserRole(''), null);
  assert.equal(normalizeUserRole(null), null);
});

test('normalizeSafeUser extracts safe profile and strips unexpected sensitive fields', () => {
  const user = normalizeSafeUser({
    id: 7,
    user_id: 'CHR-001',
    full_name: 'Maria Elena D. Santos',
    company_name: '',
    role: 'chr_personnel',
    is_active: 1,
    created_at: '2026-01-15 09:00:00',
    password_hash: '$2y$10$SHOULD_NOT_BE_EXPOSED',
  });

  assert.ok(user);
  assert.equal(user.id, 7);
  assert.equal(user.user_id, 'CHR-001');
  assert.equal(user.full_name, 'Maria Elena D. Santos');
  assert.equal(user.company_name, null);
  assert.equal(user.role, ROLE_CHR_PERSONNEL);
  assert.equal(user.is_active, true);
  assert.equal('password_hash' in user, false);

  assert.equal(normalizeSafeUser({ id: 1, user_id: 'BAD-1', role: 'admin' }), null);
  assert.equal(normalizeSafeUser(null), null);
});

test('getDefaultRouteForRole routes each role automatically without manual selection', () => {
  assert.equal(getDefaultRouteForRole(ROLE_CHR_PERSONNEL), '/chr/dashboard');
  assert.equal(getDefaultRouteForRole(ROLE_BIDDER), '/bidder/opportunities');
  assert.equal(getDefaultRouteForRole(null), '/login');
  assert.equal(getDefaultRouteForRole('unknown'), '/login');
});

test('getRoleDisplayLabel formats readable badges', () => {
  assert.equal(getRoleDisplayLabel(ROLE_CHR_PERSONNEL), 'CHR Personnel');
  assert.equal(getRoleDisplayLabel(ROLE_BIDDER), 'Bidder / Supplier');
  assert.equal(getRoleDisplayLabel(null), 'Unauthenticated');
});

test('isRouteAllowedForRole strictly separates CHR Personnel and Bidder routes', () => {
  // Unauthenticated users can only reach /login
  assert.equal(isRouteAllowedForRole('/login', null), true);
  assert.equal(isRouteAllowedForRole('/chr/dashboard', null), false);
  assert.equal(isRouteAllowedForRole('/bidder/opportunities', null), false);

  // CHR Personnel can reach all /chr/* routes and never /bidder/* routes
  assert.equal(isRouteAllowedForRole('/chr/dashboard', ROLE_CHR_PERSONNEL), true);
  assert.equal(isRouteAllowedForRole('/chr/export', ROLE_CHR_PERSONNEL), true);
  assert.equal(isRouteAllowedForRole('/chr/procurements/12', ROLE_CHR_PERSONNEL), true);
  assert.equal(isRouteAllowedForRole('/bidder/opportunities', ROLE_CHR_PERSONNEL), false);
  assert.equal(isRouteAllowedForRole('/bidder/submit-bid', ROLE_CHR_PERSONNEL), false);
  assert.equal(isRouteAllowedForRole('/bidder/my-quotations', ROLE_CHR_PERSONNEL), false);

  // Bidders can reach all /bidder/* routes and never /chr/* routes
  assert.equal(isRouteAllowedForRole('/bidder/opportunities', ROLE_BIDDER), true);
  assert.equal(isRouteAllowedForRole('/bidder/submit-bid', ROLE_BIDDER), true);
  assert.equal(isRouteAllowedForRole('/bidder/my-quotations', ROLE_BIDDER), true);
  assert.equal(isRouteAllowedForRole('/chr/dashboard', ROLE_BIDDER), false);
  assert.equal(isRouteAllowedForRole('/chr/bids', ROLE_BIDDER), false);
  assert.equal(isRouteAllowedForRole('/chr/export', ROLE_BIDDER), false);
  assert.equal(isRouteAllowedForRole('/chr/financials', ROLE_BIDDER), false);
});

test('validateLoginFormInput enforces required User ID and Password', () => {
  assert.deepEqual(validateLoginFormInput('', 'secret'), {
    valid: false,
    error: 'Please enter your assigned User ID.',
  });
  assert.deepEqual(validateLoginFormInput('A'.repeat(61), 'secret'), {
    valid: false,
    error: 'User ID must not exceed 60 characters.',
  });
  assert.deepEqual(validateLoginFormInput('CHR-001', ''), {
    valid: false,
    error: 'Please enter your password.',
  });
  assert.deepEqual(validateLoginFormInput('CHR-001', 'valid-pass'), {
    valid: true,
    error: '',
  });
});
