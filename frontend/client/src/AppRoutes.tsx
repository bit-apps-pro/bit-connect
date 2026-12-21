import { StyleProvider } from '@ant-design/cssinjs'
import { FOLLOWING_PATH } from '@pages/following/following-path'
import Topics from '@pages/topics'
import TopicArchive from '@pages/topics/archive'
import { useAppEssentials } from '@plugin-commons/utils/useAppEssentials'
import MotionProvider from '@shared/motion/motion-provider'
import useApplyTheme from '@shared/theme/use-apply-theme'
import PageErrorBoundary from '@utilities/page-error-boundary'
import { externalLoginUrl } from '@utils/auth-urls'
import { layerInlineThemeStyles } from '@utils/layer-inline-theme-styles'
import { routePath } from '@utils/route-path'
import { createAntDesignStyleContainer } from '@utils/themeUtils'
import { App as AntApp, ConfigProvider, notification, theme } from 'antd'
import { useAtom, useAtomValue } from 'jotai'
import { lazy, Suspense, useEffect, useLayoutEffect, useMemo } from 'react'
import { Navigate, Route, Routes, useLocation, useNavigate, useSearchParams } from 'react-router'

import addedPortalRoutes from './added-portal-routes'
import NotifyContext from './common/context/NotifyContext'
import { $isDarkTheme } from './common/globalStates/$appConfig'
import $navigate from './common/globalStates/$navigate'
import { useNotificationConfig, useResponsiveNotification } from './common/hooks/useNotificationConfig'
import config from './config/config'
import { buttonTheme, darkThemeConfig, inputTheme, lightThemeConfig, selectTheme } from './config/theme'
import Error404 from './pages/Error404'
import Layout from './pages/Layout'
import PostDetailsSkeleton from './pages/Post/ui/post-details-skeleton'

// The topic list is the portal's front door and loads with the app. Every other
// page is its own chunk, fetched on first visit, so a reader landing on the
// list does not also download the topic page, profile, notifications and the
// sign-in screens. Layout's <Suspense> covers the pages inside it; the auth
// pages sit outside it and get their own below.
const PostDetailsPage = lazy(() => import('./pages/Post/PostDetailsPage'))
const UserProfilePage = lazy(() => import('./pages/User'))
const NotificationsPage = lazy(() => import('./pages/Notifications'))
const FollowingPage = lazy(() => import('./pages/following'))
const Login = lazy(() => import('./pages/Auth/LoginPage'))
const Signup = lazy(() => import('./pages/Auth/RegisterPage'))
const VerifyEmail = lazy(() => import('./pages/Auth/VerifyEmailPage'))
const ForgotPassword = lazy(() => import('./pages/Auth/ForgotPasswordPage'))

// The topic page's skeleton, shown while its chunk downloads as well as while
// its data loads. Without this boundary Layout's generic "Loading" line came
// first and the skeleton only after it, so one visit showed two loading
// states. The skeleton is a small module with no page code behind it, so it
// loads with the app.
const postPage = (
  <Suspense fallback={<PostDetailsSkeleton />}>
    <PostDetailsPage />
  </Suspense>
)

const { darkAlgorithm, defaultAlgorithm } = theme

const styleContainer = createAntDesignStyleContainer()
export const routeList: {
  element: React.ReactNode
  index: boolean
  path: string
}[] = [
  { element: <Topics />, index: false, path: '/' },
  // Deeper pages of the list. These are a crawl path rather than a UI — the
  // server marks them noindex, and the app uses infinite scroll — so this route
  // exists so anyone who does follow one lands on the list instead of a 404.
  { element: <Topics />, index: false, path: '/page/:pageNumber' },
  // Two segments, so this never competes with the single-segment `/:postName`
  // below even if a topic is ever given the slug "user".
  {
    element: <UserProfilePage />,
    index: false,
    path: '/user/:userSlug'
  },
  // A single static segment, which React Router ranks above the dynamic
  // `/:postName` below — so this still wins even if somebody publishes a topic
  // with the slug "notifications". Nothing here is public: the page renders a
  // sign-in prompt for a guest, and every query it makes is scoped to the
  // current session server-side.
  {
    element: <NotificationsPage />,
    index: false,
    path: '/notifications'
  },
  // What the member follows. Static, and as private as the notifications page.
  {
    element: <FollowingPage />,
    index: false,
    path: FOLLOWING_PATH
  },
  // Pages plugins draw, each a static segment the server serves the shell at.
  ...addedPortalRoutes.map(route => ({ element: route.element, index: false, path: route.path })),
  // Term archives (`/tag/api`, `/topic/question`). Also two segments, but React
  // Router ranks the static `/user` prefix above this dynamic one, so the
  // profile route above still wins. Unknown segments render 404 here, matching
  // the server, which only claims archive URLs whose term actually resolves.
  {
    element: <TopicArchive />,
    index: false,
    path: '/:archiveSegment/:termSlug'
  },
  {
    element: postPage,
    index: false,
    path: '/:postName'
  },
  // A link to one reply: the topic page, scrolled to it. Three segments, so it
  // competes with neither route above. The id is not constrained to digits here —
  // React Router has no syntax for it — so the page treats a malformed one the
  // same as a reply that no longer exists.
  {
    element: postPage,
    index: false,
    path: '/:postName/comment/:commentId'
  },

  {
    element: <Error404 />,
    index: false,
    path: '*'
  }
]

function VerifyEmailRedirect() {
  const [params] = useSearchParams()
  const { pathname } = useLocation()
  const token = params.get('bit_connect_token')
  const emailToken = params.get('bit_connect_email_token')
  const uid = params.get('bit_connect_uid')

  // Either permalink form — see utils/route-path.ts.
  if (pathname.replace(/\/+$/, '') === '/verify-email') return

  // An email *change* confirmation. Handled by the same page but a different
  // endpoint, so the token is forwarded under its own name rather than being
  // flattened into `token` — the page has to know which flow it is finishing.
  if (emailToken && uid) {
    return (
      <Navigate
        replace
        to={routePath(
          `/verify-email?email_token=${encodeURIComponent(emailToken)}&uid=${encodeURIComponent(uid)}`
        )}
      />
    )
  }

  if (token) {
    const destination = uid
      ? `/verify-email?token=${encodeURIComponent(token)}&uid=${encodeURIComponent(uid)}`
      : `/verify-email?token=${encodeURIComponent(token)}`
    return <Navigate replace to={routePath(destination)} />
  }
}

function PortalAccessGuard({ children }: { children: React.ReactNode }) {
  const { hash, pathname, search } = useLocation()
  if (config.PORTAL_ACCESS === 'logged_in' && !config.IS_LOGGED_IN) {
    const redirectPath = `${pathname}${search}${hash}`
    const loginUrl = externalLoginUrl(redirectPath)
    if (loginUrl) {
      // A server render has no `window` to navigate; emit nothing and let the
      // client perform the redirect once it mounts.
      if (typeof window === 'undefined') return
      window.location.href = loginUrl
      return
    }
    const redirect = encodeURIComponent(redirectPath)
    return <Navigate replace to={routePath(`/login?redirect_to=${redirect}`)} />
  }
  return <>{children}</>
}

export default function AppRoutes() {
  const [navigateUrl, setNavigateUrl] = useAtom($navigate)
  const navigate = useNavigate()
  const isDarkTheme = useAtomValue($isDarkTheme)
  useApplyTheme(isDarkTheme)
  const themeTokens = isDarkTheme ? darkThemeConfig : lightThemeConfig
  const themeAlgorithm = isDarkTheme ? darkAlgorithm : defaultAlgorithm
  // Placement follows the viewport — see useNotificationConfig for the tunables.
  const [baseNotificationApi, contextHolderNotification] =
    notification.useNotification(useNotificationConfig())
  const notificationApi = useResponsiveNotification(baseNotificationApi)

  const notifyContextValue = useMemo(() => ({ notificationApi }), [notificationApi])

  useAppEssentials()
  useLayoutEffect(() => layerInlineThemeStyles(), [])

  useEffect(() => {
    if (navigateUrl && navigateUrl !== '') {
      navigate(routePath(navigateUrl), { replace: true })
      setNavigateUrl('')
    }
  }, [navigate, navigateUrl, setNavigateUrl])

  // Every link the app builds goes through routePath(), but a path can still
  // arrive in the other form — a notification target, a link an extension
  // builds. Settle it here, without a history entry, so the address bar always
  // names the URL the server treats as canonical.
  const { hash, pathname, search } = useLocation()
  useEffect(() => {
    const settled = routePath(pathname)
    if (settled !== pathname) navigate(`${settled}${search}${hash}`, { replace: true })
  }, [hash, navigate, pathname, search])

  return (
    <ConfigProvider
      theme={{
        algorithm: themeAlgorithm,
        components: {
          Button: buttonTheme(isDarkTheme),
          Input: inputTheme(isDarkTheme),
          Select: selectTheme(isDarkTheme),
          Tree: {
            indentSize: 12,
            paddingXS: 6
          }
        },
        token: themeTokens
      }}
    >
      <StyleProvider container={styleContainer} hashPriority="high" layer>
        {/* No wp-admin notices here: they are admin concerns whose server
            variables the portal never injects, and rendering them only dragged
            the admin app's config into the public bundle. */}
        {/* // TODO: separate the context providers into different component for performance */}
        {/* Gives the imperative dialogs (modal.confirm in the post and comment
            menus) the theme above; antd's static Modal.confirm cannot see a
            ConfigProvider and warns about it. component={false} so no wrapper
            element lands between StyleProvider and the routes. */}
        <AntApp component={false}>
        <MotionProvider>
        <NotifyContext.Provider value={notifyContextValue}>
          {contextHolderNotification}
          <VerifyEmailRedirect />
          <PageErrorBoundary path={pathname}>
          <Routes>
            {/* Auth routes (outside layout) */}
            <Route element={<Suspense><Login /></Suspense>} path="/login" />
            <Route element={<Suspense><Signup /></Suspense>} path="/register" />
            <Route element={<Suspense><VerifyEmail /></Suspense>} path="/verify-email" />
            <Route element={<Suspense><ForgotPassword /></Suspense>} path="/forgot-password" />

            {/* Main routes (inside layout, guarded by portal access) */}
            <Route
              element={
                <PortalAccessGuard>
                  <Layout />
                </PortalAccessGuard>
              }
              path="/"
            >
              {routeList.map(route => (
                <Route element={route.element} index={route.index} key={route.path} path={route.path} />
              ))}
            </Route>
          </Routes>
          </PageErrorBoundary>
        </NotifyContext.Provider>
        </MotionProvider>
        </AntApp>
      </StyleProvider>
    </ConfigProvider>
  )
}
