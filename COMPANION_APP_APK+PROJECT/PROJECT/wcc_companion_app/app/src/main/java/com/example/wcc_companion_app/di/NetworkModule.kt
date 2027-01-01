package com.example.wcc_companion_app.di

import android.content.Context
import com.example.wcc_companion_app.BuildConfig
import com.example.wcc_companion_app.data.remote.AuthHeaders
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.repository.AuthRepository
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.Cookie
import okhttp3.CookieJar
import okhttp3.HttpUrl
import okhttp3.logging.HttpLoggingInterceptor
import okhttp3.Interceptor
import okhttp3.OkHttpClient
import retrofit2.Retrofit
import retrofit2.converter.gson.GsonConverterFactory
import java.security.KeyStore
import java.security.cert.CertificateFactory
import java.util.concurrent.TimeUnit
import javax.inject.Named
import javax.inject.Singleton
import javax.net.ssl.SSLContext
import javax.net.ssl.SSLSocketFactory
import javax.net.ssl.TrustManagerFactory
import javax.net.ssl.X509TrustManager

@Module
@InstallIn(SingletonComponent::class)
object NetworkModule {

    @Provides
    @Singleton
    @Named("AuthInterceptor")
    fun provideAuthInterceptor(authRepository: AuthRepository): Interceptor =
        // the rules live in data/remote/AuthHeaders.kt (CA-12 device key; CA-96 a request naming its own key)
        AuthHeaders.interceptor(
            deviceToken = authRepository::deviceToken,
            apiKey = authRepository::getApiKey,
            credentials = authRepository::getCredentials,
            onPairingRevoked = authRepository::onPairingRevoked,
        )

    @Provides
    @Singleton
    @Named("DynamicBaseUrlInterceptor")
    fun provideDynamicBaseUrlInterceptor(authRepository: AuthRepository): Interceptor {
        return Interceptor { chain ->
            var request = chain.request()
            val newBaseUrl = authRepository.getServerUrl()?.toHttpUrlOrNull()
            
            if (newBaseUrl != null) {
                val newUrlBuilder = request.url.newBuilder()
                    .scheme(newBaseUrl.scheme)
                    .host(newBaseUrl.host)
                    .port(newBaseUrl.port)
                if (request.header("DynamicBaseUrl-Skip") != null) {
                    // Bypass prepending api/v1/resources
                    request = request.newBuilder()
                        .removeHeader("DynamicBaseUrl-Skip")
                        .url(newUrlBuilder.build())
                        .build()
                } else {
                    // Prepend base path segments (e.g., "api/v1")
                    val baseSegments = newBaseUrl.pathSegments.filter { it.isNotEmpty() }
                val originalPath = request.url.encodedPath.trimStart('/')
                val fullPath = if (baseSegments.isEmpty()) {
                    originalPath
                } else {
                    baseSegments.joinToString("/") + "/" + originalPath
                }
                
                    newUrlBuilder.encodedPath("/$fullPath")
                    request = request.newBuilder().url(newUrlBuilder.build()).build()
                }
            }
            
            chain.proceed(request)
        }
    }

    @Provides
    @Singleton
    // CA-25: one cookie per name/domain/path, latest wins - the old per-host list sent the sign-in's
    // stale pre-sign-in session id first and the app looked signed out right after signing in
    fun provideCookieJar(authRepository: AuthRepository): CookieJar =
        com.example.wcc_companion_app.data.remote.MergingCookieJar(quiet = { authRepository.isPaired() })   // CA-12

    @Provides
    @Singleton
    fun provideOkHttpClient(
        @ApplicationContext context: Context,
        @Named("AuthInterceptor") authInterceptor: Interceptor,
        @Named("DynamicBaseUrlInterceptor") dynamicBaseUrlInterceptor: Interceptor,
        cookieJar: CookieJar
    ): OkHttpClient {
        // Open Beta: never log request/response bodies in release (credentials / forms).
        val logging = HttpLoggingInterceptor().apply {
            level = if (BuildConfig.DEBUG) {
                HttpLoggingInterceptor.Level.BASIC
            } else {
                HttpLoggingInterceptor.Level.NONE
            }
        }
        val builder = OkHttpClient.Builder()
            .connectTimeout(15, TimeUnit.SECONDS)
            .readTimeout(15, TimeUnit.SECONDS)
            .writeTimeout(15, TimeUnit.SECONDS)
            .cookieJar(cookieJar)
            .addInterceptor(logging)
            .addInterceptor(dynamicBaseUrlInterceptor)
            .addInterceptor(authInterceptor)
            // CA-55 (web X-09 step 13): a queued send also carries its drain's sync id, and says when it was left unsent
            .addInterceptor { chain ->
                val req = chain.request()
                val extra = com.example.wcc_companion_app.data.sync.ClientSync.headers(
                    req.header(com.example.wcc_companion_app.data.sync.ClientSync.ACTION_ID) != null)
                if (extra.isEmpty()) chain.proceed(req)
                else chain.proceed(req.newBuilder().apply { extra.forEach { (k, v) -> header(k, v) } }.build())
            }
            // CA-04: measure server time - phone time from every answer's Date header, so
            // offline work carries when it was made on the SERVER's clock
            .addNetworkInterceptor { chain ->
                val response = chain.proceed(chain.request())
                com.example.wcc_companion_app.data.sync.QueueClock.observeServerDate(response.header("Date"))
                response
            }

        // CA-28: no hand-built trust store any more. res/xml/network_security_config.xml already trusts
        // system + user + @raw/plant_ca (the plant's mkcert CA) for every host, and OkHttp's default
        // trust manager follows that config on Android 7+ (minSdk 24). The old copy loaded and parsed
        // every system CA on the main thread before the first frame, for the same trust set.

        return builder.build()
    }

    @Provides
    @Singleton
    fun provideWccApiService(
        okHttpClient: OkHttpClient
    ): WccApiService {
        return Retrofit.Builder()
            .baseUrl("https://localhost/") // placeholder: the interceptor swaps in the saved https address (CA-06)
            .client(okHttpClient)
            .addConverterFactory(GsonConverterFactory.create())
            .build()
            .create(WccApiService::class.java)
    }

    /**
     * CA-28: the same API on the same client (cookie jar, interceptors, connections) but NOT following
     * redirects - for the /login.php session sign-in only. The server answers it 302 -> /hub.php and
     * the app used to follow that and download the rendered hub page on every sign-in (every sync,
     * every 90 s). The session cookie comes with the 302 itself, which is all the app needs.
     */
    @Provides
    @Singleton
    @Named("signIn")
    fun provideSignInApi(
        okHttpClient: OkHttpClient
    ): WccApiService {
        return Retrofit.Builder()
            .baseUrl("https://localhost/")
            .client(okHttpClient.newBuilder().followRedirects(false).followSslRedirects(false).build())
            .addConverterFactory(GsonConverterFactory.create())
            .build()
            .create(WccApiService::class.java)
    }
}
