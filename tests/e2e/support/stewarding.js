// session.php's `stewarding` (#456) for the mocked people in the presentation specs:
// which Stewarding pages the server says they may use. These are fixtures, not a rule.
// The server computes the real answer (StewardAccess), and StewardAccessTest pins it
// for every role.

const pages = (allowed) => ({
  administration: false,
  moderation: false,
  direct_message_inspection: false,
  revision_review: false,
  system_status: false,
  operational_settings: false,
  ...allowed,
});

export const STEWARDING = {
  superAdmin: pages({ administration: true, moderation: true, system_status: true, operational_settings: true }),
  admin: pages({ administration: true, moderation: true, system_status: true }),
  globalModerator: pages({ moderation: true }),
  roomOwner: pages({ administration: true, moderation: true }),
  roomModerator: pages({ moderation: true }),
  none: pages({}),
  /** The given pages on top of another answer, e.g. a privacy review switched on. */
  with: (base, allowed) => ({ ...base, ...allowed }),
};
