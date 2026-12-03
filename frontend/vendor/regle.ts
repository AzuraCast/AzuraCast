import {
    createRule,
    createScopedUseRegle,
    defineRegleConfig,
    Maybe,
} from "@regle/core";
import {
    alpha,
    alphaNum,
    between,
    decimal,
    email,
    integer,
    isFilled,
    maxLength,
    minLength,
    numeric,
    required,
    sameAs,
    url,
    withMessage,
} from "@regle/rules";
import zxcvbn from "zxcvbn";
import { useTranslate } from "~/vendor/gettext.ts";

export const isValidPassword = createRule({
    validator: (value: Maybe<string>) => {
        if (!isFilled(value)) {
            return true;
        }

        return zxcvbn(value).score > 2;
    },
    message: () => {
        const { $gettext } = useTranslate();
        return $gettext("This password is too common or insecure.");
    },
});

export const isValidHexColor = createRule({
    validator: (value: Maybe<string>) =>
        !isFilled(value) || /^#?[0-9A-F]{6}$/i.test(value),
    message: () => {
        const { $gettext } = useTranslate();
        return $gettext(
            "This field must be a valid, non-transparent 6-character hex color.",
        );
    },
});

const hasUrlHost = (value: string): boolean => {
    try {
        return new URL(value).hostname !== "";
    } catch {
        return false;
    }
};

// Must match StationPlaylist::REMOTE_URL_PATTERN and the `remote:` protocol in azuracast.liq.
const remoteUrlPattern = /^https?:\/\/[A-Za-z0-9._~:/?#[\]@!$&()*+,;=%-]+$/;

export const isValidRemoteUrl = createRule({
    validator: (value: Maybe<string>) => {
        if (!isFilled(value)) {
            return true;
        }

        return remoteUrlPattern.test(value) && hasUrlHost(value);
    },
    message: () => {
        const { $gettext } = useTranslate();
        return $gettext("The remote URL must be a valid http or https URL.");
    },
});

export const { useRegle: useAppRegle } = defineRegleConfig({
    rules: () => {
        const { $gettext } = useTranslate();

        return {
            required: withMessage(
                required,
                $gettext("This field is required."),
            ),
            minLength: withMessage(minLength, ({ $params: [min] }) => {
                return $gettext(
                    "This field must have at least %{min} letters.",
                    {
                        min: String(min),
                    },
                );
            }),
            maxLength: withMessage(maxLength, ({ $params: [max] }) => {
                return $gettext(
                    "This field must have at most %{max} letters.",
                    {
                        max: String(max),
                    },
                );
            }),
            between: withMessage(between, ({ $params: [min, max] }) => {
                return $gettext(
                    "This field must be between %{min} and %{max}.",
                    {
                        min: String(min),
                        max: String(max),
                    },
                );
            }),
            alpha: withMessage(
                alpha,
                $gettext("This field must only contain alphabetic characters."),
            ),
            alphaNum: withMessage(
                alphaNum,
                $gettext(
                    "This field must only contain alphanumeric characters.",
                ),
            ),
            numeric: withMessage(
                numeric,
                $gettext("This field must only contain numeric characters."),
            ),
            integer: withMessage(
                integer,
                $gettext("This field must be a valid integer."),
            ),
            decimal: withMessage(
                decimal,
                $gettext("This field must be a valid decimal number."),
            ),
            email: withMessage(
                email,
                $gettext("This field must be a valid e-mail address."),
            ),
            sameAs: withMessage(sameAs, ({ $params: [_value, otherName] }) => {
                return $gettext(
                    "This field must match the %{otherName} value.",
                    {
                        otherName: String(otherName),
                    },
                );
            }),
            url: withMessage(url, $gettext("This field must be a valid URL.")),
            isValidPassword,
            isValidHexColor,
            isValidRemoteUrl,
        };
    },
    modifiers: {
        autoDirty: false,
    },
});

export const {
    useScopedRegle: useAppScopedRegle,
    useCollectScope: useAppCollectScope,
} = createScopedUseRegle({ customUseRegle: useAppRegle });
