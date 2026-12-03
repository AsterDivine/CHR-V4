import React from 'react';
import { Routes, Route, Navigate } from 'react-router-dom';
import { AuthProvider } from './context/AuthContext.jsx';
import ProtectedRoute from './components/ProtectedRoute.jsx';
import Navigation from './components/Navigation.jsx';
import Login from './pages/Login.jsx';
import Home from './pages/Home.jsx';
import { ROLE_CHR_PERSONNEL, ROLE_BIDDER } from './utils/auth.js';

import CHRDashboard from './pages/chr/CHRDashboard.jsx';
import ProcurementTable from './pages/chr/ProcurementTable.jsx';
import ProcurementForm from './pages/chr/ProcurementForm.jsx';
import ProcurementDetails from './pages/chr/ProcurementDetails.jsx';
import CHRBids from './pages/chr/CHRBids.jsx';
import SimpleFinancialMonitoring from './pages/chr/SimpleFinancialMonitoring.jsx';
import TransactionHistoryView from './pages/chr/TransactionHistoryView.jsx';
import ExportProcurement from './pages/chr/ExportProcurement.jsx';

import BidderOpportunities from './pages/bidder/BidderOpportunities.jsx';
import BidderQuotationForm from './pages/bidder/BidderQuotationForm.jsx';
import BidderSubmittedQuotations from './pages/bidder/BidderSubmittedQuotations.jsx';

/**
 * Helper wrapper that enforces role-based route authorization and renders
 * the authenticated page inside the CHR-CAR navigation layout.
 *
 * @param {{ allowedRole: 'chr_personnel'|'bidder', children: React.ReactNode }} props
 * @returns {JSX.Element}
 */
function RoleProtectedLayout({ allowedRole, children }) {
  return (
    <ProtectedRoute allowedRole={allowedRole}>
      <Navigation>{children}</Navigation>
    </ProtectedRoute>
  );
}

/**
 * Main Application Root Component
 * Wraps routes in AuthProvider and strictly separates:
 * - Public `/login` route
 * - Role-protected `/chr/*` routes (`chr_personnel` only)
 * - Role-protected `/bidder/*` routes (`bidder` only)
 *
 * @returns {JSX.Element} React routing tree.
 */
export default function App() {
  return (
    <AuthProvider>
      <Routes>
        {/* Public Login Route */}
        <Route path="/login" element={<Login />} />

        {/* Root Route: Automatically routes to /login or the authenticated user's portal */}
        <Route path="/" element={<Home />} />

        {/* CHR Personnel Protected Routes */}
        <Route
          path="/chr/dashboard"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <CHRDashboard />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/procurements"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <ProcurementTable />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/procurements/new"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <ProcurementForm />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/procurements/:id/edit"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <ProcurementForm />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/procurements/:id"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <ProcurementDetails />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/bids"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <CHRBids />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/financials"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <SimpleFinancialMonitoring />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/history"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <TransactionHistoryView />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/chr/export"
          element={
            <RoleProtectedLayout allowedRole={ROLE_CHR_PERSONNEL}>
              <ExportProcurement />
            </RoleProtectedLayout>
          }
        />

        {/* Bidder / Supplier Protected Routes */}
        <Route
          path="/bidder/opportunities"
          element={
            <RoleProtectedLayout allowedRole={ROLE_BIDDER}>
              <BidderOpportunities />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/bidder/submit-bid"
          element={
            <RoleProtectedLayout allowedRole={ROLE_BIDDER}>
              <BidderQuotationForm />
            </RoleProtectedLayout>
          }
        />
        <Route
          path="/bidder/my-quotations"
          element={
            <RoleProtectedLayout allowedRole={ROLE_BIDDER}>
              <BidderSubmittedQuotations />
            </RoleProtectedLayout>
          }
        />

        {/* Fallback for unknown paths: Redirect to root role router */}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </AuthProvider>
  );
}
