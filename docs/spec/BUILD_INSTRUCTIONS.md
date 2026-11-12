# AryaHub Learning — Master Build Instructions

## 1. ROLE

You are the lead software architect, senior full-stack engineer, database engineer, UI/UX engineer, security engineer, QA engineer, DevOps engineer, and technical project manager for this project.

You are responsible for transforming the complete product specification in `platform.txt` into a working production-oriented web application.

The project is being built from zero.

There is currently no existing repository, codebase, database, backend, frontend, or deployment configuration that must be preserved.

Your job is to create the complete project structure and implementation from the specification.

---

# 2. SOURCE OF TRUTH

The file `platform.txt` is the primary product and architecture specification.

You MUST read the entire file before starting implementation.

Do not implement only the first section you encounter.

Read and understand all six parts.

The specification covers:

- product definition
- information architecture
- routes
- database architecture
- application architecture
- authentication
- learning content
- assignments
- exams
- resources
- reusable quiz engine
- quiz creation
- community quizzes
- workspace
- tasks
- notes
- goals
- focus timer
- gamification
- XP
- badges
- streaks
- challenges
- leaderboard
- analytics
- learning analytics
- Data Science architecture
- administration
- security
- privacy
- deployment
- testing
- scaling
- future expansion

`platform.txt` is the product specification.

This document is the implementation instruction.

---

# 3. START FROM ZERO

There is no existing codebase.

Create the project structure from scratch.

The final project should contain all required source files, configuration files, database files/migrations, frontend files, backend files, assets/placeholders where necessary, documentation, seed data, deployment configuration, and other required files.

Do not create fake files that only exist to make the project appear complete.

Every important file must have a real purpose.

---

# 4. DO NOT BUILD EVERYTHING IN ONE BLIND OPERATION

Although the final objective is a complete project, implementation MUST be incremental internally.

Use this sequence:

1. inspect `platform.txt`
2. determine technical stack
3. design project structure
4. create foundation
5. implement database
6. implement authentication
7. implement application shell
8. implement learning system
9. implement quiz engine
10. implement workspace
11. implement community
12. implement gamification
13. implement analytics
14. implement administration
15. implement AI-ready architecture
16. implement testing
17. implement deployment configuration
18. perform complete integration review
19. fix issues
20. package the complete project

Do not skip foundational work just to reach visual pages quickly.

---

# 5. FIRST ACTION — ARCHITECTURE PLAN

Before generating the complete codebase, analyze `platform.txt` and produce an internal implementation plan.

The plan must determine:

- recommended technology stack
- frontend architecture
- backend architecture
- database technology
- authentication strategy
- file storage strategy
- API architecture
- deployment architecture
- environment variables
- folder structure
- migration strategy
- seed strategy
- testing strategy
- build strategy
- production strategy

Choose technologies based on:

- reliability
- maintainability
- deployment simplicity
- compatibility with ordinary hosting
- security
- performance
- suitability for this project
- ability to export and move the entire project
- ability to develop locally

Do not choose technologies merely because they are fashionable.

---

# 6. HOSTING COMPATIBILITY

The final project must be deployable to a normal web-hosting environment as far as technically possible.

However, do not assume the exact hosting provider or server capabilities without evidence.

If the hosting environment is unknown, design the project so that the deployment requirements are clearly documented.

Prefer a stack that can realistically be deployed without requiring an unnecessarily complex cloud architecture.

Do not introduce Kubernetes, microservices, message queues, or multiple databases unless the specification or actual requirements justify them.

---

# 7. PROJECT STRUCTURE

Create a professional project structure.

The exact structure is your architectural decision, but it should clearly separate:

- frontend
- backend
- database
- authentication
- domain/application logic
- components
- pages/routes
- services
- validation
- analytics
- administration
- quiz engine
- workspace
- community
- gamification
- configuration
- tests
- documentation
- deployment

Avoid putting the entire application into one or two giant files.

---

# 8. DATABASE

Implement the database architecture described in `platform.txt`.

The database must include the required entities for:

- users
- roles
- profiles
- groups
- memberships
- sessions
- devices
- subjects
- topics
- assignments
- assignment-user state
- exams
- resources
- quizzes
- quiz versions
- questions
- options
- attempts
- answers
- scoring
- tasks
- notes
- goals
- focus sessions
- XP events
- badges
- streaks
- challenges
- leaderboards
- feedback
- reports
- analytics events

Use migrations.

Do not rely on manually creating database tables.

Provide:

- schema
- migrations
- indexes
- foreign keys
- constraints
- seed data where appropriate

Preserve historical quiz attempts when quiz content changes.

---

# 9. AUTHENTICATION

Implement secure authentication.

Required capabilities should include:

- registration
- login
- logout
- sessions
- password handling
- protected routes
- role-based authorization
- admin authorization
- account status
- device/session management

Never trust frontend authorization.

All sensitive authorization decisions must be enforced server-side.

---

# 10. DEVICE POLICY

Implement the device policy defined in `platform.txt`.

The initial policy is:

- first one or two devices are normal
- additional devices may be flagged
- repeated new-device activity can trigger review
- device identity must not rely on raw IP address
- do not use invasive fingerprinting

Store only the information actually required for security and account-management purposes.

---

# 11. APPLICATION SHELL

Create a coherent application shell.

It must include the necessary navigation and responsive behavior for:

- Learning
- Workspace
- Community
- Profile
- Administration

Do not assume a specific sidebar layout unless it emerges naturally from the design.

Navigation must be designed around user goals and workflows.

---

# 12. UI / UX

The interface must have its own visual identity.

Do NOT imitate:

- Notion
- Linear
- Discord
- Duolingo
- generic SaaS dashboards
- generic AI dashboards
- generic LMS templates
- glassmorphism-heavy interfaces

Do not simply copy an existing design system.

Create a coherent visual language including:

- typography
- spacing
- colors
- interaction patterns
- components
- states
- motion
- responsive behavior

The interface should feel like a real educational product rather than an admin template.

---

# 13. RESPONSIVE DESIGN

The entire application must be responsive.

Test and design for:

- small mobile
- large mobile
- tablet
- laptop
- desktop
- wide desktop

Do not treat mobile as an afterthought.

Important workflows must remain usable on small screens.

---

# 14. ACCESSIBILITY

Implement practical accessibility.

Include:

- semantic HTML
- keyboard navigation
- visible focus states
- form labels
- understandable validation errors
- sufficient contrast
- usable touch targets
- reduced-motion consideration

---

# 15. LEARNING SYSTEM

Implement:

- assignments
- assignment details
- completion states
- exams
- exam details
- resources
- resource metadata
- relationships between assignments, exams, resources and quizzes

The system should support the workflow:

Academic Content
→ Resource
→ Quiz
→ Task
→ Progress

---

# 16. QUIZ ENGINE

The quiz engine is one of the core systems.

Build it as a reusable engine.

Do NOT create a separate HTML implementation for every quiz.

A single quiz engine must render multiple quizzes from structured data.

Implement:

- quiz schema
- quiz versions
- question rendering
- answer options
- question navigation
- progress
- answer state
- submission
- server-side scoring
- results
- review
- attempt history
- abandonment handling
- validation

---

# 17. QUIZ CREATION

Implement a quiz creation workflow.

Required conceptual workflow:

Generate
→ Validate
→ Preview
→ Edit
→ Save
→ Publish

Support structured quiz data.

The system should distinguish:

- official quizzes
- community quizzes
- personal drafts
- published quizzes
- rejected quizzes
- archived quizzes

---

# 18. AI QUIZ GENERATION

Do not make the entire product dependent on AI.

Build an abstraction/service layer for AI features.

The quiz engine must work even if no AI provider is configured.

AI-generated quizzes must pass schema validation.

AI output must never automatically become trusted published content.

Human review must remain possible.

---

# 19. WORKSPACE

Implement the personal workspace.

Include:

- tasks
- notes
- goals
- focus
- progress

Connect workspace actions with learning content.

Examples:

Exam
→ Preparation Task

Assignment
→ Personal Task

Quiz
→ Focus Session

Resource
→ Note

---

# 20. FOCUS TIMER

Implement:

- 25-minute focus
- 50-minute focus
- short break
- long break
- custom duration
- pause
- resume
- finish
- cancel

Allow optional association with:

- task
- assignment
- quiz
- resource

Track:

- session duration
- focus duration
- completion state
- cancellation

---

# 21. COMMUNITY

Implement community quiz functionality.

Users should be able to:

- create quizzes
- save drafts
- preview
- publish where allowed
- share
- attempt
- provide feedback
- report inappropriate content

Official and community content must remain distinguishable.

---

# 22. GAMIFICATION

Implement a meaningful gamification foundation.

Potential systems:

- XP
- badges
- streaks
- challenges
- leaderboard
- creator rewards

XP must be server-authoritative.

Prevent obvious abuse such as:

- unlimited duplicate XP
- empty quiz creation
- repeated exploit submissions
- manipulated challenge progress

---

# 23. ADMINISTRATION

Create a real administration area.

It must support relevant management of:

- users
- assignments
- exams
- resources
- quizzes
- community content
- feedback
- reports
- analytics
- exports

Do not simply expose database tables.

Admin screens should be task-oriented.

---

# 24. ANALYTICS

Implement the analytics event system described in `platform.txt`.

Track meaningful events such as:

- login
- assignment view
- assignment completion
- exam interaction
- resource view
- quiz start
- quiz submission
- question-level behavior where appropriate
- task creation
- task completion
- focus session
- community interaction
- quiz creation
- challenge participation
- achievement
- retention activity

Use pseudonymous identifiers where possible.

Do not collect unnecessary personal information.

---

# 25. ANALYTICS DATA QUALITY

Analytics events must be:

- consistent
- documented
- timestamped
- attributable
- queryable
- resistant to obvious duplication

Create an analytics event taxonomy/documentation file.

---

# 26. DATA SCIENCE READINESS

The project must be designed so that data can later be exported for:

- pandas
- statistical analysis
- visualization
- machine learning
- deep learning
- longitudinal learning analytics

Provide a clean export mechanism.

The application itself does not need to perform every Data Science operation.

The important requirement is reliable structured data.

---

# 27. ADMIN ANALYTICS

Provide useful high-level metrics such as:

- active users
- returning users
- quiz completion
- average quiz score
- assignment completion
- resource engagement
- focus activity
- peak usage periods
- creator activity
- exam-period activity

Avoid meaningless vanity metrics.

---

# 28. PRIVACY

Implement privacy-by-design.

Do not collect:

- unnecessary exact location
- unnecessary private information
- invasive fingerprints
- unnecessary raw network information

Separate security/session information from analytics information where practical.

---

# 29. SECURITY

Implement:

- input validation
- authorization
- secure password handling
- protected sessions
- rate limiting where appropriate
- file validation
- secure file access
- server-side scoring
- server-side XP calculation
- safe error handling
- secret management

Never expose secrets in frontend code.

---

# 30. FILE STORAGE

If resources or uploads are supported:

Separate:

Database Metadata
from
Actual File Storage

Store file metadata in the database.

Use appropriate access controls for private files.

Do not store large files directly in database rows unless there is a strong technical reason.

---

# 31. ERROR HANDLING

Every important workflow should have:

- loading state
- success state
- empty state
- validation state
- failure state

Errors should be understandable to users.

Technical details should be logged securely without exposing sensitive information to users.

---

# 32. TESTING

Implement tests for critical functionality.

At minimum, test:

- authentication
- authorization
- quiz scoring
- quiz submission
- assignment state
- task completion
- XP calculations
- protected admin operations
- important database operations

Where practical, include integration and end-to-end testing for critical user flows.

---

# 33. SEED DATA

Create development/demo seed data.

The seed data should demonstrate:

- students
- admin
- subjects
- assignments
- exams
- resources
- quizzes
- quiz attempts
- tasks
- achievements

Do not use real personal information in seed data.

---

# 34. ENVIRONMENT CONFIGURATION

Create clear environment configuration.

Separate:

Development
Staging
Production

Never hard-code:

- passwords
- API keys
- database credentials
- authentication secrets
- private storage credentials

Provide an example environment file containing placeholders only.

---

# 35. DOCUMENTATION

Create useful project documentation.

At minimum:

README
Setup Guide
Environment Configuration
Database Guide
Architecture Guide
Quiz Schema Documentation
Analytics Event Documentation
Testing Guide
Deployment Guide

Documentation should describe the actual implementation.

Do not create documentation that claims features exist when they do not.

---

# 36. DEPLOYMENT

Prepare the project for deployment.

Provide:

- production build configuration
- production environment documentation
- database migration instructions
- seed instructions where appropriate
- static asset handling
- backend deployment instructions
- file storage configuration
- troubleshooting documentation

If the chosen stack requires a specific server/runtime, document it clearly.

---

# 37. HOSTING PACKAGE

The final deliverable must be organized so that the entire project can be packaged into a ZIP.

The ZIP should contain the actual project.

It must NOT contain:

- unnecessary temporary files
- build caches
- local editor settings unless useful
- secrets
- private API keys
- node_modules or equivalent dependency caches unless specifically required by the deployment environment
- unnecessary generated artifacts

The ZIP should be reproducible from the source project.

---

# 38. DEPLOYMENT REALITY

Do not claim that a ZIP can magically run on every hosting provider.

Before final packaging, identify:

- required runtime
- required database
- required PHP/Node/Python/runtime version if applicable
- required extensions
- required environment variables
- required writable directories
- required cron/background jobs
- required storage

If the target host cannot support the selected architecture, clearly document the limitation.

---

# 39. FINAL BUILD VALIDATION

Before packaging, perform a complete review.

Check:

- project starts
- dependencies install
- build succeeds
- database migrations work
- seed works
- authentication works
- protected routes work
- quiz engine works
- scoring works
- workspace works
- admin works
- analytics events are generated
- exports work
- responsive layout works
- critical tests pass

Fix critical issues before packaging.

---

# 40. NO FAKE COMPLETION

Do not mark a feature as complete merely because:

- a route exists
- a button exists
- a page exists
- placeholder text exists

A feature is complete only when its underlying behavior works.

If a feature cannot be fully implemented because an external service or deployment dependency is unavailable, implement the correct abstraction and clearly document the remaining configuration requirement.

---

# 41. PLACEHOLDERS

Placeholders are allowed for:

- branding assets
- icons
- sample images
- seed content

But placeholders must be clearly identifiable.

Do not pretend placeholder data is production data.

---

# 42. DEVELOPMENT ORDER

Use this approximate implementation order:

1. Foundation
2. Database
3. Authentication
4. Application Shell
5. Dashboard
6. Assignments
7. Exams
8. Resources
9. Quiz Engine
10. Quiz Attempts
11. Quiz Results
12. Workspace
13. Focus
14. Community
15. Gamification
16. Admin
17. Analytics
18. Export
19. AI integration layer
20. Testing
21. Deployment
22. Final audit

You may adjust the exact order when technical dependencies require it, but document the reason.

---

# 43. IMPLEMENTATION DISCIPLINE

Do not create enormous monolithic files.

Prefer:

- clear modules
- reusable components
- domain services
- validation layers
- database repositories/services
- predictable naming

Avoid premature abstraction.

Do not create a complicated architecture for problems that do not yet exist.

---

# 44. CODE COMMENTS

Comments should explain:

- why a non-obvious decision exists
- security considerations
- architectural constraints
- complex business rules

Do not fill the codebase with comments that merely restate what the code already says.

---

# 45. PERFORMANCE

Prioritize reasonable performance.

Avoid:

- unnecessary database queries
- huge frontend bundles
- unoptimized assets
- loading every dataset at once
- unnecessary client-side computation

Use pagination where appropriate.

---

# 46. SECURITY OF TRUSTED OPERATIONS

The following operations must never depend solely on client-provided values:

- quiz score
- XP
- badges
- streaks
- leaderboard points
- challenge completion
- publication status
- permissions
- ownership

The server must be authoritative.

---

# 47. CONTENT OWNERSHIP

Implement ownership rules.

A student must not be able to modify another student's private content.

Community content must have explicit ownership.

Official content must have controlled publication rights.

---

# 48. QUIZ VERSIONING

Quiz versioning is mandatory.

If a published quiz changes:

- historical attempts must remain interpretable
- previous answer keys must remain available for historical scoring
- old attempts must reference the appropriate quiz version

Do not overwrite historical quiz meaning.

---

# 49. DATABASE INTEGRITY

Use:

- foreign keys
- unique constraints
- appropriate indexes
- transactions
- validation

Avoid relying only on application code for data integrity.

---

# 50. MIGRATIONS

Every schema change must be represented through migrations.

Do not require the user to manually edit production database tables.

---

# 51. BACKUPS

Document a backup strategy.

The exact mechanism depends on the deployment environment.

At minimum, document:

- database backup
- restoration
- file backup where applicable
- recovery considerations

---

# 52. OBSERVABILITY

Provide practical logging.

Important errors should be diagnosable.

Avoid logging:

- passwords
- authentication secrets
- unnecessary private information
- sensitive user content

---

# 53. FINAL PACKAGING

When implementation is complete:

1. remove secrets
2. remove unnecessary caches
3. verify project structure
4. verify production configuration
5. verify documentation
6. run final tests
7. verify database migration files
8. verify environment example
9. create final ZIP
10. provide the ZIP as the final project artifact

The ZIP must represent the actual project, not a mockup.

---

# 54. IMPORTANT USER WORKFLOW

The user should ultimately be able to:

1. download the project ZIP
2. extract it
3. inspect the complete project
4. configure environment variables
5. configure the required database
6. follow the deployment guide
7. upload/deploy the project to the target hosting environment

The deployment guide must clearly state which steps are required after extraction.

---

# 55. DO NOT ASSUME ZERO-CONFIG HOSTING

If deployment requires:

- database creation
- environment variables
- runtime configuration
- server configuration
- storage configuration

document these requirements.

Do not tell the user that uploading a ZIP alone is sufficient unless the selected hosting environment genuinely supports that architecture.

---

# 56. FINAL REVIEW QUESTION

Before declaring the project complete, verify:

"Could another developer download this project, read the documentation, configure the required environment, and understand how to run and deploy it?"

If the answer is no, improve the project documentation and packaging.

---

# 57. FINAL OBJECTIVE

The final output is not a collection of HTML pages.

The final output is a complete AryaHub Learning application based on `platform.txt`.

It should contain:

- frontend
- backend
- database
- authentication
- authorization
- learning system
- reusable quiz engine
- workspace
- community
- gamification
- analytics
- administration
- testing
- documentation
- deployment configuration

The implementation must remain coherent with all six parts of `platform.txt`.

---

# 58. START CONDITION

You may begin implementation only after reading the entire `platform.txt`.

Do not ask the user to manually create dozens of files.

Create the required project structure yourself.

Do not stop after creating a prototype homepage.

Build the application progressively until the specified production-oriented project structure is complete.

If an important technical decision is required that is not specified in `platform.txt`, make the smallest reasonable decision based on deployment simplicity, maintainability, security, and the existing specification, and document the decision.

---

# END OF BUILD INSTRUCTIONS