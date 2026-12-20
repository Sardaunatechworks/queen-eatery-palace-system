# QUEEN'S PALACE EATERY & EVENT HALL
## System-Wide Performance, Bandwidth Optimisation & Traffic Protection
### Technical Implementation Prompt

**Project:** Queen's Palace Eatery & Event Hall Management System  
**Implementation Type:** System-wide performance optimisation and infrastructure hardening  
**Priority:** High  
**Primary Objective:** Reduce unnecessary bandwidth consumption, improve application response times, optimise database operations and protect the hosting environment.

---

# 1. ROLE AND IMPLEMENTATION EXPECTATIONS

Act as a Senior Full-Stack Software Engineer, PHP Backend Architect, React Performance Engineer, MySQL Database Specialist and Web Infrastructure Engineer.

Your responsibility is to conduct a comprehensive technical audit and implement measurable performance improvements across the existing Queen's Palace application.

This is an optimisation and hardening exercise, not a complete application rebuild.

**Existing technology stack:**
- Frontend: React 19 + Vite.
- Backend: PHP 8.3 MVC architecture.
- Database: MySQL 8.
- Hosting: DirectAdmin shared hosting.
- Payment gateway: Paystack.
- Deployment: Existing production domain and hosting environment.

Preserve the existing architecture, business logic, user workflows, integrations, permissions and database relationships.

Do not introduce a new framework, database platform, cloud infrastructure or unnecessary third-party dependency.

# 2. PRIMARY IMPLEMENTATION OBJECTIVES

Implement the following eight optimisation areas:

1. API optimisation.
2. Smart polling and request management.
3. API response optimisation.
4. Image and static asset optimisation.
5. Browser and server-side caching.
6. Database performance optimisation.
7. Bandwidth monitoring and reporting.
8. Traffic protection and infrastructure security.

All changes must be production-ready, measurable, testable and compatible with the current DirectAdmin hosting environment.

# 3. PHASE ONE: SYSTEM-WIDE PERFORMANCE AUDIT

Before changing code, inspect the entire existing application.

## 3.1 Frontend audit

Review:
- React components and page structures.
- API service and request utilities.
- React hooks and useEffect dependencies.
- Dashboard components.
- Cashier POS.
- Kitchen dashboard.
- Admin dashboard.
- Customer-facing pages.
- QR guest ordering.
- Notification systems.
- Image and asset loading.
- Route navigation and lazy loading.
- Repeated component rendering.
- Background network requests.

Identify:
- Duplicate API requests.
- Unnecessary component fetching.
- Multiple polling processes for the same endpoint.
- Requests triggered by unnecessary React re-renders.
- API calls that retrieve information already available in application state.
- Large JavaScript bundles.
- Unnecessary asset downloads.
- Components loading more information than they display.

## 3.2 Backend audit

Inspect:
- PHP controllers.
- Services and repositories.
- API routes.
- Middleware.
- Authentication and authorization.
- Database query execution.
- Response serialization.
- File uploads and downloads.
- Notification endpoints.
- Reporting endpoints.
- Error handling.

Identify:
- Repeated database queries.
- N+1 query problems.
- Expensive dashboard queries.
- Unnecessary joins.
- Large API responses.
- Missing indexes.
- Endpoints returning entire database collections.
- Inefficient file delivery.
- Unrestricted API access.
- Excessive request frequency.

## 3.3 Infrastructure audit

Inspect:
- DirectAdmin hosting configuration.
- Apache configuration and available modules.
- PHP configuration.
- MySQL configuration and available monitoring.
- Existing .htaccess rules.
- Existing compression configuration.
- Cache headers.
- Static asset delivery.
- Apache access logs.
- Apache error logs.
- Available bandwidth statistics.

**Important:** Identify the actual sources of bandwidth consumption before attributing the problem to any particular module.

Produce a baseline report containing:

| Metric | Baseline |
|---|---|
| Monthly bandwidth consumption | Measure |
| Daily bandwidth consumption | Measure |
| API requests per minute | Measure |
| Most frequently requested endpoints | Identify |
| Largest API responses | Identify |
| Slowest API endpoints | Identify |
| Database query duration | Measure |
| Largest static assets | Identify |
| Duplicate requests | Identify |
| HTTP error rate | Measure |

Do not fabricate baseline measurements. If hosting access logs are unavailable, clearly document the limitation.

# 4. PHASE TWO: API OPTIMISATION

Optimise API communication across all application modules.

## 4.1 Centralised API request management

Review and improve the existing frontend API service.

Implement a centralised request management layer that supports:

- Request deduplication.
- Request cancellation where appropriate.
- Configurable request timeouts.
- Consistent error handling.
- Response handling.
- Authentication handling.
- Retry policies for safe operations.
- Request identification and debugging.

If multiple components request the same resource simultaneously, reuse the same in-flight request where safe.

Do not deduplicate independent financial or transactional operations.

## 4.2 Eliminate unnecessary API requests

Review all dashboard modules.

Examples:

- Do not reload the entire dashboard when only an order status changes.
- Do not fetch complete order histories to display today's orders.
- Do not reload menu information unnecessarily.
- Do not repeatedly fetch staff information when permissions have not changed.
- Do not retrieve entire inventory records for a low-stock summary.
- Do not request the same notification collection from multiple components independently.

Use targeted API endpoints and controlled state updates.

## 4.3 Module-specific API optimisation

**Cashier**
- Optimise active orders retrieval.
- Optimise menu search.
- Optimise table information.
- Optimise customer lookup.
- Optimise payment status updates.
- Avoid unnecessarily reloading the entire POS interface.

**Kitchen**
- Retrieve only active kitchen orders.
- Exclude completed and archived orders from normal active-order requests.
- Update order status without reloading the complete dashboard.
- Retrieve only the information required for kitchen preparation.
- Preserve table numbers for QR dine-in orders.

**Admin**
- Optimise dashboard statistics.
- Retrieve reports on demand.
- Separate summary statistics from detailed records.
- Avoid loading every staff member, order or inventory item when opening the dashboard.
- Fetch large datasets only when the relevant module is opened.

**Customer and QR ordering**
- Retrieve only available and sellable menu items.
- Avoid unnecessary repeated menu downloads.
- Preserve existing order tracking and checkout functionality.

# 5. PHASE THREE: SMART POLLING AND REQUEST MANAGEMENT

Implement a centralised polling strategy.

Do not allow every dashboard component to independently create uncontrolled polling intervals.

## 5.1 Polling configuration

Create a central configuration for polling intervals.

Use these initial recommendations as configurable starting values:

| Module / Resource | Suggested interval |
|---|---:|
| Kitchen active orders | 5–8 seconds |
| Cashier active orders | 10–15 seconds |
| Admin notifications | 30–60 seconds |
| Admin dashboard summaries | 60–120 seconds |
| Customer order tracking | 10–15 seconds |
| Menu information | Fetch on demand, then cache |
| Staff and permissions | Fetch on authentication or explicit refresh |

These are starting points, not mandatory fixed values. Validate the actual operational requirements before finalising them.

## 5.2 Visibility-aware polling

Implement browser visibility detection.

Requirements:

- Pause non-essential polling when the browser tab becomes inactive.
- Resume polling when the tab becomes active.
- Immediately refresh relevant operational data after returning to an active tab.
- Prevent multiple timers from running for the same resource.
- Clean up intervals when components unmount.
- Prevent requests from overlapping.
- Prevent polling after logout.
- Handle network disconnections gracefully.

Do not pause essential workflows in a way that prevents staff from completing active transactions.

## 5.3 Network awareness

Implement network status detection.

When connectivity is lost:

- Display a clear connection warning.
- Avoid continuously retrying failed requests.
- Use controlled exponential backoff for eligible requests.
- Preserve unsaved form data where safe.
- Clearly indicate when a transaction has not been confirmed by the server.

When connectivity returns:

- Resume normal data retrieval.
- Refresh relevant application data.
- Do not automatically repeat financial transactions or order submissions without idempotency protection.

## 5.4 Polling architecture

Use a shared polling manager or equivalent existing application architecture.

Each resource should have:
- A defined polling interval.
- A single active polling process.
- A defined visibility policy.
- A defined retry policy.
- A defined cleanup mechanism.

Avoid introducing WebSockets or SSE solely for optimisation unless the existing hosting environment supports them reliably and the measured benefits justify the additional complexity.

# 6. PHASE FOUR: API RESPONSE OPTIMISATION

Reduce the amount of data transferred between frontend and backend.

## 6.1 Targeted response structures

Create dedicated response structures for different application modules.

Examples:

**Dashboard summary**
Return only:
- Today's sales.
- Total orders.
- Pending orders.
- Completed orders.
- Low-stock item count.
- Relevant financial summaries.

Do not return complete order records for a summary dashboard.

**Cashier order list**
Return:
- Order reference.
- Order type.
- Customer or guest name.
- Table number where applicable.
- Total amount.
- Payment status.
- Order status.
- Creation time.
- Required order items.

**Kitchen order list**
Return:
- Order reference.
- Table number.
- Order type.
- Required food items.
- Quantities.
- Preparation notes.
- Current kitchen status.

**Inventory summary**
Return:
- Product name.
- Current quantity.
- Reorder threshold.
- Stock status.

Detailed records should be retrieved only when requested.

## 6.2 Pagination

Implement server-side pagination for large collections.

Apply it to:
- Orders.
- Customers.
- Inventory.
- Menu management where appropriate.
- Staff.
- Transactions.
- Audit logs.
- Reports where suitable.

Recommended defaults:

- 20 records per page for administrative lists.
- 25 records per page for order history.
- Configurable page sizes with a sensible maximum.

Support:
- Page number or cursor.
- Page size.
- Search.
- Filtering.
- Sorting.
- Total count where needed.

Do not load thousands of database records into the browser.

## 6.3 Response compression

Where supported by the hosting environment, enable GZIP or Brotli compression for eligible text-based responses.

Prioritise:
- JSON.
- JavaScript.
- CSS.
- HTML.
- SVG.

Verify that compression is actually enabled through response headers.

Do not compress already compressed image formats unnecessarily.

## 6.4 Response consistency

Preserve all existing frontend contracts or update all dependent consumers together.

Do not remove required fields from:
- Financial calculations.
- Receipt generation.
- Paystack verification.
- Order processing.
- Kitchen tickets.
- Inventory movements.
- Reports.

# 7. PHASE FIVE: IMAGE AND STATIC ASSET OPTIMISATION

Optimise all images and static assets.

## 7.1 Image optimisation

Audit:
- Menu images.
- Restaurant gallery.
- Event hall images.
- Website banners.
- Product images.
- Staff profile images.
- Uploaded documents where relevant.

Implement:

- WebP or AVIF where browser compatibility permits.
- JPEG fallback where necessary.
- Proper image resizing.
- Compression.
- Responsive image delivery where appropriate.
- Lazy loading for below-the-fold images.
- Explicit width and height attributes.
- Appropriate image quality settings.

Do not serve unnecessarily large original images to small mobile screens.

## 7.2 Asset loading

Implement:
- Lazy loading for non-critical assets.
- Route-level code splitting.
- Removal of unused assets.
- Removal of duplicate libraries where safe.
- Minification of production bundles.
- Proper font loading.
- Preloading only critical assets.

Do not sacrifice image quality or break existing visual layouts.

## 7.3 Upload optimisation

For newly uploaded images:

- Validate file type and MIME type.
- Validate maximum file size.
- Generate optimised versions where practical.
- Preserve a suitable original if business requirements demand it.
- Generate thumbnails for gallery previews.
- Prevent executable uploads.
- Store files outside executable directories where possible.

Never compromise existing upload security controls.

# 8. PHASE SIX: BROWSER AND SERVER-SIDE CACHING

Implement appropriate caching without compromising live restaurant operations.

## 8.1 Static asset caching

Use long-lived cache headers for versioned static assets.

Recommended approach:

- JavaScript and CSS with content hashes: long-lived immutable caching.
- Images with versioned filenames: long-lived caching.
- Fonts: long-lived caching.
- HTML application entry point: short caching or revalidation.

Use the appropriate Cache-Control, ETag and Last-Modified headers where supported.

Ensure new frontend deployments invalidate old HTML references so users do not remain stuck on outdated application versions.

## 8.2 API caching

Introduce controlled caching for relatively stable resources:

- Menu categories.
- Public menu information.
- Restaurant information.
- Public gallery.
- Other non-sensitive reference data.

Use suitable cache keys and invalidation rules.

Do not apply public caching to:
- Authentication responses.
- Customer private records.
- Staff information.
- Financial records.
- Payment information.
- Orders.
- Inventory quantities.
- Permission-sensitive data.

Use private or no-store policies for sensitive responses as appropriate.

## 8.3 Cache invalidation

When administrators update:
- Menu items.
- Prices.
- Categories.
- Availability.
- Restaurant settings.
- Other cached reference information.

Ensure relevant cached information is invalidated or refreshed promptly.

Never allow stale menu prices or availability to cause incorrect transactions.

# 9. PHASE SEVEN: DATABASE PERFORMANCE OPTIMISATION

Conduct a full MySQL performance review.

## 9.1 Query analysis

Inspect frequently executed queries and identify:

- Full table scans.
- N+1 queries.
- Repeated joins.
- Unnecessary SELECT * statements.
- Missing indexes.
- Slow filtering.
- Inefficient sorting.
- Expensive reporting queries.
- Repeated aggregation.
- Large unbounded result sets.

Use EXPLAIN and EXPLAIN ANALYZE where supported and safe.

## 9.2 Index optimisation

Review indexes on frequently queried columns, including relevant:

- Order status.
- Payment status.
- Creation timestamps.
- Customer IDs.
- Table IDs.
- Menu item IDs.
- Inventory product IDs.
- Staff IDs.
- Foreign keys.
- Transaction references.

Create composite indexes based on actual query patterns.

Avoid creating duplicate or unnecessary indexes.

Review the effect of indexes on write-heavy operations.

## 9.3 N+1 query elimination

Previously identified order-list inefficiencies must be specifically rechecked.

Where the application fetches each order's items separately:

- Replace individual queries with controlled batch retrieval.
- Group items by order ID in application memory.
- Preserve item ordering and receipt requirements.
- Ensure query sizes remain reasonable.

Apply the same principle to other modules where N+1 patterns exist.

## 9.4 Database query improvements

Implement:
- Selective field retrieval.
- Prepared statements.
- Server-side pagination.
- Appropriate joins.
- Efficient aggregation.
- Transaction-safe updates.
- Query result reuse where appropriate.

Preserve:
- Inventory transaction integrity.
- Stock movement history.
- Payment reconciliation.
- Order status rules.
- Existing financial calculations.

Never sacrifice data integrity for speed.

# 10. PHASE EIGHT: BANDWIDTH MONITORING

Implement a practical bandwidth monitoring and reporting solution compatible with DirectAdmin shared hosting.

## 10.1 Important infrastructure constraint

Do not assume PHP can directly read Apache access logs or DirectAdmin server-level bandwidth statistics.

First establish what hosting-level information is accessible.

Where raw access logs are available, use them for detailed traffic analysis.

Where they are unavailable, implement application-level monitoring and document the difference between estimated application traffic and actual hosting bandwidth consumption.

## 10.2 Application request monitoring

Create an efficient request-monitoring mechanism.

Capture suitable metadata:

- Request timestamp.
- API endpoint.
- HTTP method.
- HTTP status code.
- Response size in bytes.
- Response duration.
- Request category.
- Authenticated user identifier where appropriate.
- Request identifier.

Do not log:
- Passwords.
- Session tokens.
- Authorization headers.
- Payment secrets.
- Full sensitive customer records.
- Unnecessary personal information.

Exclude static asset requests if they cannot be measured reliably by the PHP application.

## 10.3 Bandwidth dashboard

Create a dedicated monitoring section in the existing admin dashboard, accessible only to authorised administrators.

Display:

**Overview**
- Current month's hosting bandwidth allocation.
- Used bandwidth.
- Remaining bandwidth.
- Percentage consumed.
- Estimated daily usage.
- Estimated month-end consumption.

**Traffic analysis**
- Most frequently requested API endpoints.
- Highest-response-size endpoints.
- Requests by module.
- HTTP error distribution.
- Traffic trends by day.
- Unusual traffic spikes.

**Monitoring history**
- Daily request totals.
- Daily estimated API response traffic.
- Monthly trends.
- Previous monitoring periods.

The dashboard should clearly distinguish:
1. Actual hosting bandwidth reported by DirectAdmin.
2. Application-measured API response traffic.
3. Any estimated traffic figures.

Do not present application-level estimates as exact hosting bandwidth measurements.

## 10.4 Bandwidth alerts

Implement configurable thresholds.

Recommended initial thresholds:

| Usage | Status |
|---|---|
| 50% | Normal monitoring |
| 70% | Warning |
| 85% | High usage alert |
| 95% | Critical alert |

Allow administrators to configure the monthly bandwidth allocation, initially 60GB.

Where actual hosting statistics cannot be retrieved automatically, provide a secure manual update mechanism for the monthly hosting usage figure.

## 10.5 Monitoring storage

Use an efficient aggregated monitoring design.

Avoid storing excessive per-request records indefinitely.

Implement:
- Daily aggregates.
- Monthly aggregates.
- Configurable retention.
- Cleanup of expired monitoring data.
- Protection against monitoring itself becoming a performance problem.

# 11. PHASE NINE: TRAFFIC PROTECTION AND SECURITY

Implement application-level traffic protection and use available hosting controls.

## 11.1 Rate limiting

Introduce endpoint-specific rate limiting.

Protect:
- Login.
- Registration.
- Password reset.
- Public menu endpoints.
- QR guest order submission.
- Customer order tracking.
- Search endpoints.
- Upload endpoints.
- Payment verification.
- Other sensitive operations.

Use appropriate limits based on actual workflows.

Important:
- Do not accidentally block legitimate cashier or kitchen activity.
- Use authenticated-user limits where appropriate.
- Apply IP-based controls to public endpoints.
- Account for shared restaurant networks and multiple users behind one public IP.
- Avoid overly aggressive global limits.

Implement temporary throttling and meaningful HTTP 429 responses.

## 11.2 Bot and automated traffic protection

Inspect access logs for:
- Repeated requests from individual IPs.
- Suspicious user agents.
- Requests to nonexistent paths.
- Automated vulnerability scans.
- Excessive requests to public endpoints.
- Repeated failed authentication attempts.

Where available, configure:
- DirectAdmin or Apache protection.
- Hosting-provider firewall rules.
- ModSecurity.
- Appropriate IP blocking.
- Rate limiting.
- Secure robots.txt rules for public indexing.

Do not block legitimate search engine crawlers indiscriminately.

Do not rely on robots.txt as a security control.

## 11.3 Authentication and API security

Review:
- Session security.
- Authorization checks.
- CSRF protection.
- CORS.
- IDOR protection.
- Request validation.
- File upload validation.
- SQL injection protection.
- XSS protection.
- Error disclosure.

Preserve existing RBAC and permission enforcement.

Ensure monitoring endpoints are accessible only to authorised administrators.

## 11.4 Access-log monitoring

Analyse available Apache access logs.

Identify:
- Highest bandwidth-consuming resources.
- Highest request-volume IPs.
- Most frequently accessed routes.
- Largest responses.
- Unusual HTTP methods.
- Repeated 404 requests.
- Suspicious user agents.
- Traffic spikes and their timestamps.

Provide a documented investigation process for future unusual usage.

# 12. PHASE TEN: FRONTEND PERFORMANCE

Improve application responsiveness without changing the existing design unnecessarily.

Implement where beneficial:

- React.lazy and Suspense for route-level splitting.
- Memoisation for genuinely expensive components.
- Optimised state updates.
- Removal of redundant rendering.
- Controlled loading states.
- Request cancellation.
- Virtualisation for very large lists where necessary.
- Efficient search and filtering.
- Reduced unnecessary application-wide state updates.

Do not introduce memoisation everywhere without evidence.

Preserve the existing cashier POS interaction speed and kitchen workflow.

# 13. PHASE ELEVEN: TESTING AND REGRESSION VALIDATION

Run comprehensive tests before production deployment.

## 13.1 Functional tests

Verify:
- Admin dashboard.
- Cashier POS.
- Kitchen dashboard.
- Customer ordering.
- QR guest ordering.
- Menu management.
- Inventory management.
- Payment processing.
- Receipt printing.
- Reports.
- Notifications.
- Staff permissions.
- Event hall inquiries.

## 13.2 Performance tests

Compare baseline and post-implementation measurements.

Test:
- API response time.
- Request frequency.
- Response sizes.
- Database query count.
- Database execution time.
- Dashboard loading time.
- Static asset sizes.
- Network transfer volume.

Test using realistic concurrent users and realistic order volumes.

## 13.3 Security tests

Verify:
- Rate-limit enforcement.
- Authentication protections.
- Permission restrictions.
- Session security.
- CORS configuration.
- Input validation.
- Upload restrictions.
- Payment endpoint protection.
- Monitoring dashboard access controls.

## 13.4 Business-critical regression tests

Pay particular attention to:

- No duplicate orders.
- No duplicate payments.
- No incorrect inventory deductions.
- No negative inventory.
- No unpaid order completion.
- No incorrect order totals.
- No broken QR table identification.
- No broken receipt printing.
- No missing order items.
- No stale menu pricing during checkout.

# 14. PERFORMANCE TARGETS

Use these as engineering targets, not guarantees.

| Metric | Target |
|---|---|
| Common API response time | 300–500ms where feasible |
| Dashboard initial usability | 1–3 seconds |
| Duplicate simultaneous requests | Eliminated where safe |
| Large list retrieval | Server-side pagination |
| Unnecessary background polling | Significantly reduced |
| Static asset delivery | Efficient caching |
| API response size | Reduced to necessary fields |
| Monthly bandwidth consumption | Below 30GB target |
| Bandwidth headroom | At least 50% of 60GB allocation |

The bandwidth target must be validated against actual hosting statistics, not application estimates alone.

# 15. IMPLEMENTATION RULES

Follow these rules throughout implementation:

1. Do not rebuild the application.
2. Do not replace PHP, React or MySQL.
3. Do not change the existing production database schema without documenting the reason and migration.
4. Do not delete existing business functionality.
5. Do not modify payment calculations without regression testing.
6. Do not compromise authentication or permissions.
7. Do not disable required operational notifications.
8. Do not introduce uncontrolled background processes.
9. Do not install unnecessary dependencies.
10. Do not make assumptions about DirectAdmin server capabilities.
11. Do not expose sensitive monitoring data to ordinary staff.
12. Do not deploy untested changes directly to production.

Before any database migration, take a verified backup.

Keep changes modular and maintainable.

# 16. DEPLOYMENT STRATEGY

Use a controlled deployment process.

**Stage 1: Audit**
- Inspect the current codebase.
- Establish baseline performance.
- Analyse available hosting logs.
- Document existing bottlenecks.

**Stage 2: Implementation**
- Optimise frontend requests.
- Implement smart polling.
- Optimise API responses.
- Optimise assets and caching.
- Improve database queries.
- Implement monitoring.
- Implement traffic protection.

**Stage 3: Testing**
- Run functional tests.
- Run regression tests.
- Run performance tests.
- Run security tests.
- Validate receipt printing and Paystack integration.

**Stage 4: Staging validation**
- Deploy to a staging environment where available.
- Test with realistic application workflows.
- Verify compatibility with DirectAdmin hosting.

**Stage 5: Production deployment**
- Back up production files and database.
- Deploy changes in controlled batches.
- Verify all modules.
- Monitor application errors and bandwidth.
- Maintain a rollback procedure.

Do not overwrite the existing production environment without a verified rollback plan.

# 17. FINAL DELIVERABLES

At completion, provide:

1. System performance audit report.
2. Bandwidth consumption analysis.
3. Identified root causes of excessive traffic.
4. Frontend optimisation implementation.
5. Backend API optimisation implementation.
6. Smart polling implementation.
7. API response optimisation.
8. Image and static asset optimisation.
9. Browser and server-side caching configuration.
10. Database query and index optimisation.
11. Admin bandwidth monitoring dashboard.
12. Traffic protection implementation.
13. Security assessment.
14. Before-and-after performance comparison.
15. Updated database migration scripts, if required.
16. Deployment instructions.
17. Rollback instructions.
18. Outstanding risks and recommendations.

# 18. FINAL ACCEPTANCE CRITERIA

The implementation is considered complete only when:

- All existing restaurant modules function correctly.
- Unnecessary API requests have been reduced.
- Polling is centralised and visibility-aware.
- Large API responses have been optimised.
- Large database collections use pagination.
- Identified N+1 queries have been addressed.
- Static assets use appropriate caching.
- Images are optimised.
- Bandwidth monitoring distinguishes actual hosting figures from estimates.
- Administrators can monitor bandwidth consumption.
- Configured bandwidth alerts work.
- Public endpoints have appropriate traffic protection.
- Existing payment and inventory integrity remain intact.
- Receipt printing works correctly.
- Production deployment has been validated.
- Before-and-after evidence is documented.

## FINAL ENGINEERING INSTRUCTION

Do not rush into implementation.

First inspect the entire existing application and establish measurable performance baselines. Identify the actual sources of bandwidth consumption, then prioritise fixes according to their impact.

Implement in manageable phases, validate each phase, and maintain a detailed change log.

The objective is not simply to make the application load faster. The objective is to make Queen's Palace a stable, efficient, secure and bandwidth-conscious online restaurant management platform that can operate reliably within a 60GB monthly hosting allocation.

**Preserve the existing production system, protect business data and never sacrifice operational reliability for optimisation.**
