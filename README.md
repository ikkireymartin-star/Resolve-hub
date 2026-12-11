# ResolveHub — Community Issue Resolution Platform

**ResolveHub** is a web-based community issue resolution system designed to match the 5 official stakeholder prototype guide diagrams.

## Public Community Feed

Visitors can open **Browse community updates** from the welcome screen without signing in. The public feed supports scrolling, status filters, pagination, and sharing verified report updates. Only staff-verified reports are shown; reporter names, exact addresses, and map coordinates are not displayed. Sign-in remains required for submitting or managing reports.

---

## 🎨 Stakeholder Prototype Flow Guides Implemented

### 1. Resident (User) Flow Guide
- **Splash & Login Screen**: Sign in with email or username and password; the assigned role is detected from the account table.
- **Resident Dashboard**:
  - Greeting header: *"Good day, [Name]"*.
  - 4 Action Grid Cards: 📢 **Report Issue**, 📋 **Track Report**, 📜 **Report History**, 👤 **Profile**.
  - **Recent Updates** list with real-time status badges (`Pending`, `In Progress`, `Resolved`).
- **Report Issue Screen**: Multiple category pill quick toggles, Leaflet map pin + **📍 Get Current Location** GPS detection, multi-photo attachments (Live WebCam stream / camera / gallery choice).
- **Track Report & History Screen**: Status filter tabs (`All`, `Pending`, `In Progress`, `Resolved`).
- **Report Details Screen**: Image banner preview, map location, and timeline updates.
- **Profile & Settings Screen**: Avatar header + menu list (Personal Info, Change Password, Notification Settings, App Settings, Help & Support, Log Out Confirmation Modal).
- **Mobile Bottom Navigation Bar**: `⌂ Home`, `📝 Report`, `📋 Track`, `📜 History`, `👤 Profile`.

---

### 2. Barangay Staff Flow Guide
- **Staff Dashboard (Verification Officer Command)**:
  - 4 Action Grid Cards: 🔄 **Verify Reports**, ▤ **Manage Reports**, 📢 **Announcements**, 👤 **Profile**.
- **Verify Report Screen**: Verification queue listing reports awaiting staff verification (`is_verified = 0`) with 1-click **`✅ Verify`** action buttons.
- **Announcements Board**: Publish community notices with schedule date/time.

---

### 3. Barangay Official Flow Guide
- **Official Dashboard**:
  - 4 Action Grid Cards: ▤ **Reports**, 📑 **Approvals**, 📊 **Analytics**, ⚙️ **Settings**.
  - Quick Overview Stats (`Pending`, `In Progress`, `Resolved`).
- **Report Prioritization & Assignment**: Review verified reports, set priority (Normal, Medium, High Urgency), enter urgency notes, and assign specific **Response Personnel**.
- **Report Analytics Screen**: Visual Category Breakdown charts (`Road Issue`, `Street Light`, `Garbage`, `Flooding`, `Others`).

---

### 4. Response Personnel Flow Guide
- **Response Personnel Dashboard**:
  - 4 Action Grid Cards: 📥 **Assigned Tasks**, 🚨 **Incidents**, 📍 **Map**, 👤 **Profile**.
- **Assigned Operations Queue**: Update status (`In Progress`, `Resolved`) and upload mandatory **Proof of Resolution** photos.
- **Map View Screen**: Interactive Leaflet map displaying assigned incident locations.

---

### 5. System Administrator Flow Guide
- **Admin Dashboard**:
  - 4 Action Grid Cards: 👤 **User Management**, ▤ **Reports Management**, 📊 **Map & Analytics**, ⚙️ **System Settings**.
  - System-wide statistics across all 5 ERD user tables.
- **User Management**: Add, edit, or delete user accounts across `Barangay_resident`, `Barangay_staff`, `Barangay_official`, `Response_personnel`, `System_administrator`.
- **System Settings & Audit Logs**: Application preferences, language, theme, and security audit logs.

## Authentication and access control

- Login uses the existing `users` table and its assigned role when available, while supporting accounts in the five role tables. If the login identifier matches conflicting accounts, authentication is rejected until the records are disambiguated. Unified accounts without a matching role-table record are safely mirrored on successful login so existing report and task relationships continue to use their expected IDs.
- Public registration creates Barangay Resident accounts only; any submitted role value is ignored. When the unified table exists, registrations are written there and to the resident table in one transaction. Administrators can create staff, official, response personnel, and administrator accounts from **User Management**. The initial password must be at least 12 characters and should be delivered securely.
- Authenticated pages and form actions are checked server-side by role. Residents can only view their own reports; Response Personnel see only reports and tasks assigned to their account.
- Login, registration, and logout rotate the PHP session ID; session cookies are HTTP-only and same-site. The Forgot Password page directs users to their system administrator because automated email reset is not configured.

---

## 🔑 Demo Credentials (`password123` / Admin: `admin123`)

| Role | Email / Login | Prototype Flow Features |
|---|---|---|
| **Barangay Resident** | `juan.delacruz@barangay.gov.ph` | Submit reports, track status, report history, profile. |
| **Barangay Staff** | `maria.santos@barangay.gov.ph` | Verify reports, manage reports, post announcements. |
| **Barangay Official** | `pedro.reyes@barangay.gov.ph` | Prioritize issues, assign personnel, view analytics. |
| **Response Personnel** | `mark.santos@brgy.gov.ph` | View assigned incidents, update status, upload proof photos. |
| **System Administrator** | `admin@resolvehub.com` / `admin` | User management across ERD tables, settings, audit logs. |
