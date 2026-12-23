# Figma

People can add a Figma frame to a task. Everyone on the task sees a saved copy, Pilot plans from it, the build is given the version that was approved, and people are told when the design changes afterwards. Nothing about Figma is offered until the installation has a Figma app.

## Set up

1. Create an OAuth app at [figma.com/developers/apps](https://www.figma.com/developers/apps).
2. Add the callback URL `https://<your Pilot address>/integrations/figma/callback`.
3. Give it the scopes `current_user:read`, `file_content:read` and `file_metadata:read`, and no others.
4. Set `FIGMA_CLIENT_ID` and `FIGMA_CLIENT_SECRET`.

A **private** app works only for people in the Figma team or organisation that owns it. A **public** app works for anyone, and Figma reviews it first. An installation used by several companies needs a public one.

Then each person opens **Settings, Integrations, Figma** and connects their own account. There is no team-wide connection.

## How it works

- **Adding a design:** paste a link to a frame into the message box, or use **Add design** in Task details. Links in a ticket, a request or a message are found too. A link to a whole file or page is refused with how to copy one to a frame. A task holds up to 12.
- **Whose account:** a design is read with the account of the person who added it, or who picked the ticket up. Figma's own sharing decides what they can open. If they can't, a teammate who can may open it instead. Someone who leaves the team no longer lends it their account.
- **What is kept:** a picture of the frame, decoded and written out again, and an outline of its layers: sizes, colours, spacing and text. Both stay on the chat images disk and in the database until the task finishes or the design is removed and no plan needs it. Anyone who can open the task can see them, whether or not they use Figma.
- **What the agent gets:** the picture and outline, once. Later replies name the design and the agent can look again with its `view_design` tool. They go to the team's own AI provider under the same policy as the rest of the task.
- **The plan** says what is built from existing components and where Pilot differs from the design, and records which copies it was written from. The build gets those copies, even if the file has changed.
- **Changes:** when someone opens a task, Pilot asks when the file last changed, at most every ten minutes, and reads the frame again at most once an hour. If the frame differs from the plan's, a notice offers **Update the plan** or, to approvers, **Keep plan**. Nothing changes until someone chooses.

## Limits

- Figma limits people on **View or Collab seats** to about 20 file and picture reads a month. A new or changed design takes two. When Figma says to wait, Pilot shows when it can read again and keeps using the saved copy. Asking whether a file changed has a separate, larger limit.
- A sign-in lasts 90 days and Pilot renews it. Figma keeps one per person for each app, so connecting the same account to two installations that share an app ends the first.
- Figma has no way for an app to end its own access. Disconnecting deletes the sign-in here; people can also remove Pilot in Figma under **Settings, Security, Connected apps**.
- Pilot compares the layers, not the picture. An icon redrawn at the same size, or a photo swapped inside a fill, can go unnoticed.
- Pilot doesn't compare the finished page with the design, and doesn't read variables (Figma offers those to Enterprise plans only).
